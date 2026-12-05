-- FASE 3.3 - Trigger documentos_AFTER_UPDATE idempotente
-- Aplicar despues de 2026-12-04_compra_idempotencia_migracion.sql.
-- Solo jds_carwash_test. No contiene COMMIT ni ROLLBACK.

DROP PROCEDURE IF EXISTS sp_phase33_trigger_preflight;

DELIMITER $$
CREATE PROCEDURE sp_phase33_trigger_preflight()
BEGIN
    IF DATABASE() <> 'jds_carwash_test' OR @@port <> 3307 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fase 3.3: trigger permitido solo en jds_carwash_test puerto 3307';
    END IF;

    IF (SELECT COUNT(*) FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = 'jds_carwash_test'
          AND TABLE_NAME = 'documentos_compra_aplicaciones') <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fase 3.3: ejecutar primero la migracion de idempotencia';
    END IF;

    IF (SELECT COUNT(*) FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = 'jds_carwash_test'
          AND ROUTINE_NAME = 'sp_aplicar_compra_idempotente') <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fase 3.3: falta sp_aplicar_compra_idempotente';
    END IF;
END$$
DELIMITER ;

CALL sp_phase33_trigger_preflight();
DROP PROCEDURE sp_phase33_trigger_preflight;

DROP TRIGGER IF EXISTS documentos_AFTER_UPDATE;

DELIMITER $$
CREATE TRIGGER documentos_AFTER_UPDATE AFTER UPDATE ON documentos FOR EACH ROW
BEGIN
    DECLARE countPersona INT;
    DECLARE v_request_id VARCHAR(128);
    DECLARE v_hash CHAR(64);
    DECLARE v_revision INT;
    DECLARE v_applied_count INT DEFAULT 0;

    SET v_request_id = COALESCE(@jds_purchase_request_id, '');
    SET v_hash = COALESCE(@jds_purchase_content_hash, '');
    SET v_revision = COALESCE(@jds_purchase_revision, 1);

    IF new.tipoDocumentoFinal != old.tipoDocumentoFinal THEN
        SET SQL_SAFE_UPDATES = 0;

        UPDATE documentos_pagos
        SET refDoc = new.idDocumentoFinal
        WHERE idDocumento = new.orden;
        SET SQL_SAFE_UPDATES = 1;

        IF getIdContadorByName('venta') = new.tipoDocumentoFinal
           OR getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal
           OR getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal
           OR getIdContadorByName('libranza') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_cuenta_inventario(new.orden);
        END IF;

        IF (
            SELECT COUNT(0)
            FROM tipos_de_documentos
            WHERE id = new.tipoDocumentoFinal
              AND nombre NOT IN (
                'cotizacion','eliminado','domicilio','Borrador','EnBlanco',
                'comprobante_cuentas_por_pagar','cuentas_por_pagar',
                'comprobante_compras','Pagos_cuenta_por_pagar',
                'compra_activa','comprovante_nota_debito'
              )
        ) > 0 THEN
            CALL sp_generar_movimientos_cuenta_pagos(new.orden);
        END IF;

        IF getIdContadorByName('RecaudosCuentaXCobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_abonos_cartera(new.orden);
            INSERT INTO documentos_pagos (
                idDocumento, idMedioDePago, referencia, valorPagado,
                valorTotalAPagar, valorRecibido, vueltos
            )
            SELECT idDocBase, -1,
                   CONCAT('Abono # ', new.idDocumentoFinal),
                   valorTotal, 0, 0, 0
            FROM documentos_listado_productos
            WHERE idDocumento = new.orden;
        END IF;

        IF getIdContadorByName('Pagos_cuenta_por_pagar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_abonos_credito(new.orden);
            INSERT INTO documentos_pagos (
                idDocumento, idMedioDePago, referencia, valorPagado,
                valorTotalAPagar, valorRecibido, vueltos
            )
            SELECT idDocBase, -1,
                   CONCAT('Abono # ', new.idDocumentoFinal),
                   valorTotal, 0, 0, 0
            FROM documentos_listado_productos
            WHERE idDocumento = new.orden;
        END IF;

        IF getIdContadorByName('comprobante_devolucion') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_devolucion(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_nota_debito') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_nota_debito(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
            CALL sp_aplicar_compra_idempotente(
                new.orden,
                NULLIF(v_request_id, ''),
                NULLIF(v_hash, ''),
                new.usuario,
                v_revision
            );

            SELECT COUNT(0) INTO countPersona
            FROM mst_per_proveedores
            WHERE idPersona = old.cliente;
            IF countPersona = 0 THEN
                INSERT INTO mst_per_proveedores (idPersona, usuario_creacion)
                VALUES (old.cliente, old.usuario);
            END IF;
        END IF;
    END IF;

    IF new.campo_info_5 = 'Editada' THEN
        IF getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
            SELECT COUNT(0) INTO v_applied_count
            FROM documentos_compra_aplicaciones
            WHERE id_documento = new.orden
              AND estado = 'APLICADA';

            IF v_applied_count > 0 THEN
                SIGNAL SQLSTATE '45000'
                    SET MESSAGE_TEXT = 'Edicion de compra aplicada bloqueada: se requiere reversión y reaplicación autorizada';
            END IF;

            CREATE TEMPORARY TABLE tmp_ids (id INT);
            INSERT INTO tmp_ids (id)
            SELECT id
            FROM cnt_operaciones
            WHERE idDocumento = new.orden;
            DELETE FROM cnt_transacciones
            WHERE cod_comprobante IN (SELECT id FROM tmp_ids);
            DROP TEMPORARY TABLE IF EXISTS tmp_ids;

            DELETE FROM cnt_operaciones
            WHERE idDocumento = new.orden;

            CALL sp_aplicar_compra_idempotente(
                new.orden,
                NULLIF(v_request_id, ''),
                NULLIF(v_hash, ''),
                new.usuario,
                v_revision
            );

            SELECT COUNT(0) INTO countPersona
            FROM mst_per_proveedores
            WHERE idPersona = old.cliente;
            IF countPersona = 0 THEN
                INSERT INTO mst_per_proveedores (idPersona, usuario_creacion)
                VALUES (old.cliente, old.usuario);
            END IF;
        END IF;
    END IF;
END$$
DELIMITER ;
