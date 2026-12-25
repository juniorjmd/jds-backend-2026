-- Candidate generated from the real, sanitized ORQ4-SEG-005 definitions.
-- Bind the target and backed-up catalog hashes before execution. See the report
-- for approved scope, exact context and restoration. Stop on the first error.
DELIMITER //
BEGIN NOT ATOMIC
    IF NOT (DATABASE() <=> {{ESQUEMA}}) OR @@hostname <> {{SERVIDOR}}
       OR @@port <> {{PUERTO}} OR @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Esquema incorrecto o transacción activa';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_AFTER_UPDATE'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_1}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto documentos_AFTER_UPDATE difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'sp_devolver_producto_nota_debito'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_2}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto sp_devolver_producto_nota_debito difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.VIEWS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_documentos_pagos'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(VIEW_DEFINITION, 256) = '{{HUELLA_3}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto vw_documentos_pagos difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.VIEWS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_obj_documentos_pagos'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(VIEW_DEFINITION, 256) = '{{HUELLA_4}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El objeto vw_obj_documentos_pagos difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'crearNuevoDocumentoAbonoCxP'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_5}}'
    ) OR NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_listado_productos_AFTER_INSERT'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_6}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los objetos del borrador de pago difieren del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.ROUTINES
        WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'sp_generar_movimientos_nota_debito'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ROUTINE_DEFINITION, 256) = '{{HUELLA_7}}'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La rutina contable difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_BEFORE_INSERT'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_8}}'
          AND ACTION_ORDER = 1 AND SQL_MODE = 'STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'
          AND CHARACTER_SET_CLIENT = 'utf8mb4' AND COLLATION_CONNECTION = 'utf8mb4_unicode_520_ci'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El trigger inicial de documentos difiere del respaldo SEG-005';
    END IF;
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.TRIGGERS
        WHERE TRIGGER_SCHEMA = DATABASE() AND TRIGGER_NAME = 'documentos_BEFORE_UPDATE'
          AND DEFINER = {{IDENTIDAD_QA}} AND SHA2(ACTION_STATEMENT, 256) = '{{HUELLA_9}}'
          AND ACTION_ORDER = 1 AND SQL_MODE = 'NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'
          AND CHARACTER_SET_CLIENT = 'utf8mb4' AND COLLATION_CONNECTION = 'utf8mb4_general_ci'
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El trigger previo a la actualización difiere del respaldo de compras';
    END IF;
END//
DELIMITER ;
SET @codex_mode = @@SESSION.sql_mode, @codex_charset = @@SESSION.character_set_client,
    @codex_collation = @@SESSION.collation_connection, @codex_results = @@SESSION.character_set_results;

SET SESSION sql_mode='STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER documentos_AFTER_UPDATE AFTER UPDATE ON documentos FOR EACH ROW
BEGIN
    DECLARE v_request_id VARCHAR(128);
    DECLARE v_hash CHAR(64);
    DECLARE v_revision INT;
    DECLARE v_usuario INT;
    DECLARE v_result INT;
    DECLARE v_message VARCHAR(255);
    DECLARE v_alta BOOLEAN DEFAULT FALSE;
    DECLARE v_edicion BOOLEAN DEFAULT FALSE;

    SET v_request_id = NULLIF(TRIM(@jds_purchase_request_id), '');
    SET v_hash = LOWER(TRIM(@jds_purchase_content_hash));
    SET v_revision = COALESCE(@jds_purchase_revision, 1);
    SET v_usuario = @jds_purchase_user;

    IF new.tipoDocumentoFinal != old.tipoDocumentoFinal THEN
        IF NOT (getIdContadorByName('Pagos_cuenta_por_pagar') <=> new.tipoDocumentoFinal)
           AND NOT (getIdContadorByName('comprobante_compras') <=> new.tipoDocumentoFinal)
           AND NOT (getIdContadorByName('comprobante_nota_debito') <=> new.tipoDocumentoFinal) THEN
            SET SQL_SAFE_UPDATES = 0;
            UPDATE documentos_pagos
            SET refDoc = new.idDocumentoFinal
            WHERE idDocumento = new.orden;
            SET SQL_SAFE_UPDATES = 1;
        END IF;

        IF getIdContadorByName('venta') = new.tipoDocumentoFinal
           OR getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal
           OR getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal
           OR getIdContadorByName('libranza') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision') = new.tipoDocumentoFinal
           OR getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_cuenta_inventario(new.orden);
        END IF;

        IF (SELECT COUNT(0) FROM tipos_de_documentos
            WHERE id = new.tipoDocumentoFinal
              AND nombre NOT IN ('cotizacion','eliminado','domicilio','Borrador','EnBlanco',
                                 'comprobante_cuentas_por_pagar','cuentas_por_pagar',
                                 'comprobante_compras','Pagos_cuenta_por_pagar',
                                 'compra_activa','comprovante_nota_debito','comprobante_nota_debito')) > 0 THEN
            CALL sp_generar_movimientos_cuenta_pagos(new.orden);
        END IF;

        IF getIdContadorByName('RecaudosCuentaXCobrar') = new.tipoDocumentoFinal THEN
            CALL sp_generar_abonos_cartera(new.orden);
            INSERT INTO documentos_pagos (
                idDocumento, idMedioDePago, referencia, valorPagado,
                valorTotalAPagar, valorRecibido, vueltos
            )
            SELECT idDocBase, -1, CONCAT('Abono # ', new.idDocumentoFinal),
                   valorTotal, 0, 0, 0
            FROM documentos_listado_productos
            WHERE idDocumento = new.orden;
        END IF;

        IF getIdContadorByName('Pagos_cuenta_por_pagar') = new.tipoDocumentoFinal THEN
            IF EXISTS (SELECT 1 FROM mst_mov_credito_abonos
                       WHERE comprobante = new.orden AND origen = 'pagos') THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024,
                    MESSAGE_TEXT = 'El comprobante ya registró los abonos de compra';
            END IF;
            CALL sp_generar_abonos_credito(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_devolucion') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_devolucion(new.orden);
        END IF;

        IF getIdContadorByName('comprobante_nota_debito') = new.tipoDocumentoFinal THEN
            CALL sp_generar_movimientos_nota_debito(new.orden);
        END IF;

        SET v_alta = (getIdContadorByName('comprobante_compras') <=> NEW.tipoDocumentoFinal);
    END IF;

    SET v_edicion = NOT v_alta AND NEW.campo_info_5 = 'Editada'
                    AND (getIdContadorByName('comprobante_compras') <=> NEW.tipoDocumentoFinal);
    IF v_alta OR v_edicion THEN
        IF BINARY SUBSTRING_INDEX(USER(), '@', 1) <> BINARY {{USUARIO_RUNTIME_COMPRA}} THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30023, MESSAGE_TEXT = 'Identidad SQL de compra no autorizada';
        END IF;
        IF NOT EXISTS (
            SELECT 1 FROM `session` s
            JOIN usuarios u ON u.ID = s.usuario AND CAST(u.estado AS CHAR) IN ('A', CAST(getEstado('A') AS CHAR))
            WHERE s.usuario = v_usuario AND s.estado = getEstado('A')
              AND BINARY s.`key` = BINARY @jds_purchase_session_token
        ) THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30023, MESSAGE_TEXT = 'Sesión de operador de compra no autorizada';
        END IF;
        IF NOT (@jds_purchase_document <=> NEW.orden) THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Falta el contexto de aplicación de la compra';
        END IF;
        CALL sp_registrar_compra_bloqueada(NEW.orden, v_request_id, v_hash, v_usuario, v_revision,
                                          v_edicion, OLD.fecha, v_result, v_message);
        IF v_result <> 100 THEN
            IF v_result = 409 THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = v_message;
            END IF;
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = v_message;
        END IF;

        INSERT INTO mst_per_proveedores (idPersona, usuario_creacion)
        VALUES (NEW.cliente, v_usuario)
        ON DUPLICATE KEY UPDATE idPersona = VALUES(idPersona);
    END IF;
END//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE sp_devolver_producto_nota_debito(
    IN p_linea INT, IN p_cantidad DECIMAL(16,2)
)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE origen INT DEFAULT NULL;
    DECLARE origen_bloqueado INT;
    DECLARE existencia INT;
    DECLARE disponible DECIMAL(16,2);
    DECLARE devuelto DECIMAL(16,2) DEFAULT 0;
    DECLARE revision_aplicada INT;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30022, MESSAGE_TEXT = 'La devolución requiere transacción';
    END IF;
    SELECT orden, id_existencia, cant_real_descontada INTO origen, existencia, disponible
    FROM documentos_listado_productos WHERE id = p_linea AND estado_linea_venta = 'A' FOR UPDATE;
    IF origen IS NULL OR p_cantidad IS NULL OR p_cantidad <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Línea o cantidad de devolución inválida';
    END IF;
    SELECT orden INTO origen_bloqueado FROM documentos WHERE orden = origen FOR UPDATE;
    SELECT COALESCE(MAX(revision), 0) INTO revision_aplicada FROM documentos_compra_aplicaciones
    WHERE id_documento = origen AND estado = 'APLICADA' FOR UPDATE;

    IF revision_aplicada > 0 THEN
        IF EXISTS (
            SELECT 1 FROM documentos_listado_productos d
            JOIN documentos n ON n.orden = d.orden
            LEFT JOIN documentos_listado_productos fuente
                   ON fuente.id = d.id_externo_auxiliar AND fuente.orden = origen
            WHERE d.idDocBase = origen AND d.estado_linea_venta = 'D'
              AND n.tipoDocumentoFinal = getIdContadorByName('comprobante_nota_debito')
              AND fuente.id IS NULL
        ) THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'Hay devoluciones previas sin línea de origen';
        END IF;
        SELECT COALESCE(SUM(d.cant_real_descontada), 0) INTO devuelto
        FROM documentos_listado_productos d
        JOIN documentos n ON n.orden = d.orden
        WHERE d.idDocBase = origen AND d.id_externo_auxiliar = p_linea AND d.estado_linea_venta = 'D'
          AND d.val_aux_10 = revision_aplicada
          AND n.tipoDocumentoFinal = getIdContadorByName('comprobante_nota_debito')
        FOR UPDATE;
    END IF;
    IF p_cantidad > disponible - devuelto THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La devolución supera la cantidad disponible';
    END IF;

    IF revision_aplicada = 0 THEN
        UPDATE documentos_listado_productos
        SET cant_real_descontada = cant_real_descontada - p_cantidad WHERE id = p_linea;
    END IF;
    -- Applied purchases reverse inventory when the note is closed and its
    -- operation is posted. A standalone validation cannot move their stock.
    IF revision_aplicada = 0 AND existencia > 0 THEN
        UPDATE inv_mst_producto_existencias
        SET cant_actual = cant_actual - p_cantidad, compras = compras - p_cantidad,
            reversiones = reversiones + p_cantidad
        WHERE id = existencia AND cant_actual >= p_cantidad AND compras >= p_cantidad;
        IF ROW_COUNT() <> 1 THEN
            SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Existencia insuficiente para devolver la compra';
        END IF;
    END IF;
    SELECT 100 AS _result, 'ok' AS msg, revision_aplicada AS revision_origen;
END//

CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE sp_generar_movimientos_nota_debito(IN p_nota INT)
MODIFIES SQL DATA
SQL SECURITY DEFINER
BEGIN
    DECLARE factura INT DEFAULT NULL;
    DECLARE cuenta_pagar INT;
    DECLARE cuenta_iva INT;
    DECLARE cuenta_caja INT;
    DECLARE tercero INT;
    DECLARE usuario_nota INT;
    DECLARE operacion INT;
    DECLARE total_nota DECIMAL(24,2);
    DECLARE iva_nota DECIMAL(24,2);
    DECLARE importe_cartera DECIMAL(24,2);
    DECLARE importe_medios DECIMAL(24,2);
    DECLARE invalido INT;
    DECLARE lineas INT;
    DECLARE revision_aplicada INT;
    DECLARE id_existencia_nota INT;
    DECLARE cantidad_existencia DECIMAL(24,2);
    DECLARE existencias_agotadas BOOLEAN DEFAULT FALSE;
    DECLARE existencias CURSOR FOR
        SELECT id_existencia, SUM(cant_real_descontada)
        FROM documentos_listado_productos
        WHERE orden = p_nota AND estado_linea_venta = 'D' AND id_existencia > 0
        GROUP BY id_existencia ORDER BY id_existencia;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET existencias_agotadas = TRUE;

    IF NOT @@in_transaction THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30022, MESSAGE_TEXT = 'La contabilización requiere transacción';
    END IF;
    SELECT MIN(idDocBase) INTO factura
    FROM documentos_listado_productos WHERE orden = p_nota AND estado_linea_venta = 'D'
    HAVING COUNT(DISTINCT idDocBase) = 1;
    IF COALESCE(factura, 0) <= 0 OR EXISTS (SELECT 1 FROM cnt_operaciones WHERE idDocumento = p_nota) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30024, MESSAGE_TEXT = 'Nota sin documento de origen único o ya contabilizada';
    END IF;
    SELECT origen.idCCntCPagar, origen.idCCntIvaCompra, origen.idCCntCajaGeneral, origen.cliente, nota.usuario
    INTO cuenta_pagar, cuenta_iva, cuenta_caja, tercero, usuario_nota
    FROM documentos nota JOIN vw_documentos origen ON origen.orden = factura
    WHERE nota.orden = p_nota AND nota.tipoDocumentoFinal = getIdContadorByName('comprobante_nota_debito');
    IF usuario_nota IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La nota débito no está cerrada';
    END IF;
    SELECT COALESCE(MAX(revision), 0) INTO revision_aplicada
    FROM documentos_compra_aplicaciones WHERE id_documento = factura AND estado = 'APLICADA' FOR UPDATE;

    SELECT COUNT(*), COALESCE(SUM(d.valorTotal), 0), COALESCE(SUM(d.total_IVA), 0),
           COUNT(CASE WHEN fuente.id IS NULL OR d.idDocBase <> factura OR d.estado_linea_venta <> 'D'
                        OR d.val_aux_10 <> revision_aplicada OR NOT (d.id_existencia <=> fuente.id_existencia)
                        OR d.cant_real_descontada <= 0 OR d.total_IVA < 0 OR d.total_IVA > d.valorTotal
                        OR (d.valorTotal > d.total_IVA AND COALESCE(p.idCuentaContable, 0) <= 0)
                      THEN 1 END)
    INTO lineas, total_nota, iva_nota, invalido
    FROM documentos_listado_productos d
    LEFT JOIN documentos_listado_productos fuente
           ON fuente.id = d.id_externo_auxiliar AND fuente.orden = factura AND fuente.idProducto = d.idProducto
    LEFT JOIN vw_inv_mst_producto p ON p.id = d.idProducto
    WHERE d.orden = p_nota;
    IF lineas = 0 OR invalido > 0 OR total_nota <= 0 OR (iva_nota > 0 AND COALESCE(cuenta_iva, 0) <= 0) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La nota tiene líneas o cuentas contables inválidas';
    END IF;
    IF revision_aplicada > 0 AND EXISTS (
        SELECT 1
        FROM documentos_listado_productos actual
        JOIN documentos_listado_productos fuente ON fuente.id = actual.id_externo_auxiliar
        WHERE actual.orden = p_nota
        GROUP BY fuente.id, fuente.cant_real_descontada
        HAVING COUNT(*) <> 1 OR SUM(actual.cant_real_descontada) + (
            SELECT COALESCE(SUM(previo.cant_real_descontada), 0)
            FROM documentos_listado_productos previo
            WHERE previo.id_externo_auxiliar = fuente.id AND previo.val_aux_10 = revision_aplicada
              AND previo.orden <> p_nota AND previo.estado_linea_venta = 'D'
              AND EXISTS (SELECT 1 FROM cnt_operaciones o WHERE o.idDocumento = previo.orden)
        ) > fuente.cant_real_descontada
    ) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'La nota supera la cantidad autorizada';
    END IF;

    SELECT COALESCE(SUM(a.totalAbonos), 0) INTO importe_cartera
    FROM mst_mov_credito_abonos a JOIN mst_mov_credito c ON c.id = a.id_cartera
    WHERE a.comprobante = p_nota AND a.origen = 'devolucion' AND c.idFacturaVenta = factura;
    SELECT COALESCE(SUM(p.valorPagado), 0),
           COUNT(CASE WHEN p.valorPagado <= 0 OR m.id IS NULL
                      OR COALESCE(NULLIF(m.cuentaContable, 0), cuenta_caja, 0) <= 0 THEN 1 END)
    INTO importe_medios, invalido
    FROM documentos_pagos p LEFT JOIN vw_medios m ON m.id = p.idMedioDePago
    WHERE p.idDocumento = p_nota AND p.movimiento = 'E';
    IF invalido > 0 OR importe_cartera + importe_medios <> total_nota
       OR (importe_cartera > 0 AND COALESCE(cuenta_pagar, 0) <= 0) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Los medios y la cartera no cubren el valor de la nota';
    END IF;

    INSERT INTO cnt_operaciones (usuario, fechaOperacion, fechaCreacion, nombre, descripcion, idDocumento, idPersona)
    VALUES (usuario_nota, NOW(), NOW(), 'Nota débito de compra', CONCAT('Devolución de compra ', factura), p_nota, tercero);
    SET operacion = LAST_INSERT_ID();

    IF importe_cartera > 0 THEN
        INSERT INTO cnt_transacciones (id_cuenta, valor_debito, valor_credito, fecha_transaccion,
            relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
        VALUES (cuenta_pagar, importe_cartera, 0, NOW(), 'documentos', usuario_nota, NOW(), operacion, 'Nota Debito', tercero);
    END IF;
    INSERT INTO cnt_transacciones (id_cuenta, valor_debito, valor_credito, fecha_transaccion,
        relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
    SELECT COALESCE(NULLIF(m.cuentaContable, 0), cuenta_caja), p.valorPagado, 0, NOW(),
           'documentos', usuario_nota, NOW(), operacion, 'Nota Debito', tercero
    FROM documentos_pagos p JOIN vw_medios m ON m.id = p.idMedioDePago
    WHERE p.idDocumento = p_nota AND p.movimiento = 'E';

    IF iva_nota > 0 THEN
        INSERT INTO cnt_transacciones (id_cuenta, valor_debito, valor_credito, fecha_transaccion,
            relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
        VALUES (cuenta_iva, 0, iva_nota, NOW(), 'documentos', usuario_nota, NOW(), operacion, 'Nota Debito', tercero);
    END IF;
    INSERT INTO cnt_transacciones (id_cuenta, valor_debito, valor_credito, fecha_transaccion,
        relacion_tabla, usuario, fecha_ingreso, cod_comprobante, origen_comprobante, cod_tercero)
    SELECT p.idCuentaContable, 0, SUM(d.valorTotal - d.total_IVA), NOW(),
           'documentos', usuario_nota, NOW(), operacion, 'Nota Debito', tercero
    FROM documentos_listado_productos d JOIN vw_inv_mst_producto p ON p.id = d.idProducto
    WHERE d.orden = p_nota AND d.estado_linea_venta = 'D'
    GROUP BY p.idCuentaContable HAVING SUM(d.valorTotal - d.total_IVA) > 0;

    IF NOT EXISTS (SELECT 1 FROM cnt_operaciones
                   WHERE id = operacion AND totalDebito = total_nota AND totalCredito = total_nota) THEN
        SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'El asiento de la nota débito no concilia';
    END IF;
    IF revision_aplicada > 0 THEN
        SET existencias_agotadas = FALSE;
        OPEN existencias;
        revertir_existencias: LOOP
            FETCH existencias INTO id_existencia_nota, cantidad_existencia;
            IF existencias_agotadas THEN
                LEAVE revertir_existencias;
            END IF;
            UPDATE inv_mst_producto_existencias
            SET cant_actual = cant_actual - cantidad_existencia, compras = compras - cantidad_existencia,
                reversiones = reversiones + cantidad_existencia
            WHERE id = id_existencia_nota AND cant_actual >= cantidad_existencia AND compras >= cantidad_existencia;
            IF ROW_COUNT() <> 1 THEN
                SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO = 30021, MESSAGE_TEXT = 'Existencia insuficiente para cerrar la nota';
            END IF;
        END LOOP;
        CLOSE existencias;
    END IF;
END//
DELIMITER ;

SET SESSION sql_mode=''; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER={{DEFINER_OBJETOS_QA}} SQL SECURITY DEFINER VIEW `vw_documentos_pagos` AS select `documentos_pagos`.`id` AS `id`,`documentos_pagos`.`idDocumento` AS `idDocumento`,`documentos_pagos`.`idMedioDePago` AS `idMedioDePago`,`documentos_pagos`.`valorPagado` AS `valorPagado`,`documentos_pagos`.`valorTotalAPagar` AS `valorTotalAPagar`,`documentos_pagos`.`valorRecibido` AS `valorRecibido`,`documentos_pagos`.`vueltos` AS `vueltos`,`documentos_pagos`.`referencia` AS `referencia`,CASE WHEN pago_cxp.orden IS NOT NULL THEN pago_cxp.idDocumentoFinal ELSE documentos_pagos.refDoc END AS refDoc,`vw_medios`.`nombre` AS `nombreMedioDePago`,`vw_medios`.`descripcion` AS `descripcionMedioDePago`,`vw_medios`.`cuentaContable` AS `cuentaContable`,`vw_medios`.`nombreCuentaContable` AS `nombreCuentaContable` from (`documentos_pagos` left join `vw_medios` on(`documentos_pagos`.`idMedioDePago` = `vw_medios`.`id`)) LEFT JOIN documentos AS pago_cxp ON pago_cxp.orden = documentos_pagos.idDocumento AND pago_cxp.tipoDocumentoFinal IN (getIdContadorByName('Pagos_cuenta_por_pagar'), getIdContadorByName('comprobante_compras'))
UNION ALL
SELECT -abono.id, cartera.idFacturaVenta, -1, abono.totalAbonos, 0, 0, 0,
       CONCAT('Abono # ', comprobante.idDocumentoFinal), comprobante.idDocumentoFinal,
       NULL, NULL, NULL, NULL
FROM mst_mov_credito_abonos AS abono
JOIN mst_mov_credito AS cartera ON cartera.id = abono.id_cartera
JOIN documentos AS comprobante ON comprobante.orden = abono.comprobante
WHERE abono.origen = 'pagos'
  AND NOT EXISTS (
      SELECT 1 FROM documentos_pagos AS historico
      WHERE historico.idDocumento = cartera.idFacturaVenta AND historico.idMedioDePago = -1
        AND historico.referencia = CONCAT('Abono # ', comprobante.idDocumentoFinal)
  )//
DELIMITER ;

SET SESSION sql_mode=''; SET NAMES utf8mb4 COLLATE utf8mb4_uca1400_ai_ci;
DELIMITER //
CREATE OR REPLACE ALGORITHM=UNDEFINED DEFINER={{DEFINER_OBJETOS_QA}} SQL SECURITY DEFINER VIEW `vw_obj_documentos_pagos` AS select `documentos_pagos`.`id` AS `id`,`documentos_pagos`.`idDocumento` AS `idDocumento`,`documentos_pagos`.`idMedioDePago` AS `idMedioDePago`,`documentos_pagos`.`valorPagado` AS `valorPagado`,`documentos_pagos`.`valorTotalAPagar` AS `valorTotalAPagar`,`documentos_pagos`.`valorRecibido` AS `valorRecibido`,`documentos_pagos`.`vueltos` AS `vueltos`,`documentos_pagos`.`referencia` AS `referencia`,`documentos_pagos`.`refDoc` AS `refDoc`,json_object('id',coalesce(`documentos_pagos`.`id`,0),'idDocumento',coalesce(`documentos_pagos`.`idDocumento`,0),'idMedioDePago',coalesce(`documentos_pagos`.`idMedioDePago`,0),'valorPagado',coalesce(`documentos_pagos`.`valorPagado`,1),'valorTotalAPagar',coalesce(`documentos_pagos`.`valorTotalAPagar`,0),'valorRecibido',coalesce(`documentos_pagos`.`valorRecibido`,0),'vueltos',coalesce(`documentos_pagos`.`vueltos`,0),'nombreMedio',coalesce(`vw_medios`.`nombre`,''),'referencia',coalesce(`documentos_pagos`.`referencia`,0),'refDoc',coalesce(`documentos_pagos`.`refDoc`,0)) AS `obj` from (vw_documentos_pagos AS documentos_pagos left join `vw_medios` on(`documentos_pagos`.`idMedioDePago` = `vw_medios`.`id`))//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} PROCEDURE `crearNuevoDocumentoAbonoCxP`(IN `_usuario` INT , in idCliente int , in _establecimiento int)
BEGIN
declare _esta int;
declare _caja int;
declare _documento_creado int;
declare _clienteNombre text;
SELECT coalesce(nombreCompleto, 'NA')  into _clienteNombre FROM  mst_per_clientes where id = idCliente ;
    SET SQL_SAFE_UPDATES = 0;
    UPDATE documentos SET estado = 2
    WHERE usuario = _usuario
      AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                      WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    SET SQL_SAFE_UPDATES = 1;


    insert into documentos(     tipoDocumentoFinal , id_cliente , cliente , caja, establecimiento,  usuario, cod_vendedor, campo_info_5, campo_info_6 ,campo_info_1,campo_info_2)
          values( getIdTipoDocumentoPorNombre('Borrador_pagos_cuenta_por_pagar'), idCliente, idCliente ,0, _establecimiento ,_usuario,_usuario,   'NO_FACTURABLE' , 'Pagos_cuenta_por_pagar' , 'Comprobante' , _clienteNombre);
          SET SESSION group_concat_max_len = 1000000;
	set  _documento_creado = LAST_INSERT_ID() ;
    	select 100 as _result , 'Documento creador con exito' as msg , _documento_creado as idIngresado ;
END//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER `documentos_listado_productos_AFTER_INSERT` AFTER INSERT ON `documentos_listado_productos` FOR EACH ROW BEGIN
 SET SQL_SAFE_UPDATES = 0;
  if   getIdContadorByName('comprobante_cuentas_por_pagar') <>  new.tipoDocumento and
		 getIdContadorByName('cuentas_por_pagar') <>  new.tipoDocumento and
		  getIdContadorByName('comprobante_compras') <>  new.tipoDocumento and
		   getIdContadorByName('Pagos_cuenta_por_pagar') <>  new.tipoDocumento and
		    getIdContadorByName('compra_activa') <>  new.tipoDocumento then
             UPDATE documentos SET estado = 2
             WHERE usuario = new.usuario
               AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                               WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    else
             UPDATE documentos SET estado = 2
             WHERE tipoDocumentoFinal IN (
                 getIdContadorByName('comprobante_cuentas_por_pagar'),
                 getIdContadorByName('cuentas_por_pagar'), getIdContadorByName('comprobante_compras'),
                 getIdContadorByName('Pagos_cuenta_por_pagar'), getIdContadorByName('compra_activa'))
               AND NOT EXISTS (SELECT 1 FROM documentos_compra_aplicaciones
                               WHERE id_documento = documentos.orden AND estado = 'APLICADA');
    end if;

		update documentos
		set cantidadVendida = cantidadVendida + new.cant_real_descontada,
		valorParcial = valorParcial + new.total_presioSinIVa ,
		descuento = (new.total_descuento  ) + descuento,
		estado = 1 ,
		valorIVA = valorIVA + new.total_IVA,
		valorTotal = new.valorTotal + valorTotal  where orden = new.orden ;

END//
DELIMITER ;

SET SESSION sql_mode='STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_unicode_520_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER `documentos_BEFORE_INSERT` BEFORE INSERT ON `documentos` FOR EACH ROW BEGIN

 DECLARE _id_cierre_activo INT;
    DECLARE _id_cierre_p_activo INT;
    DECLARE cont2 INT;
    DECLARE _id_medio_pago_efectivo INT;
    DECLARE _id_establecimiento INT;
    DECLARE prefijo VARCHAR(45);
    DECLARE idFinalEstablecido VARCHAR(45);
    DECLARE idCont INT;
    DECLARE _nom_tip_documento VARCHAR(45);
    DECLARE numContadores INT;
    DECLARE idEmpleado BIGINT;
    DECLARE personaVendedor BIGINT;

 IF getIdContadorByName('comprobante_cuentas_por_pagar') <> new.tipoDocumentoFinal  then
	set new.fecha = curdate();
end if;
	set new.hora = curtime();
SELECT idPersona INTO personaVendedor FROM usuarios WHERE ID = NEW.usuario;
SELECT COALESCE((SELECT id FROM vw_mst_per_empleados_vendedores
                 WHERE idPersona = personaVendedor), 0) INTO idEmpleado;
IF idEmpleado = 0 THEN
    INSERT INTO mst_per_empleados (tipo, idPersona, monto_dia, usuario_creacion)
    VALUES ((SELECT id FROM mst_per_empleados_tipos WHERE nombre = 'vendedor'),
            personaVendedor, 1000, NEW.usuario)
    ON DUPLICATE KEY UPDATE idPersona = VALUES(idPersona);

    -- Read the current row after the unique-key wait, even at REPEATABLE READ.
    SET idEmpleado = NULL;
    SELECT e.id INTO idEmpleado
    FROM mst_per_empleados e
    JOIN mst_per_empleados_tipos t ON t.id = e.tipo
    WHERE e.idPersona = personaVendedor AND t.nombre LIKE '%vendedor%'
    LIMIT 1 FOR UPDATE;
    IF idEmpleado IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La persona no tiene un empleado vendedor válido';
    END IF;
END IF;

set new.vendedor = idEmpleado ;
set new.cod_vendedor  = idEmpleado ;
set new.cliente = coalesce(new.cliente ,
 coalesce((SELECT par_id FROM parametros where cod_parametro = 'ID_CLIENTE_GENERICO'),0));

set new.id_cliente = new.cliente ;
 SELECT COUNT(0) INTO numContadores
        FROM contadores
        WHERE estado = getEstado('A')
          AND establecimiento = new.establecimiento
          AND tipoContador = new.tipoDocumentoFinal;

        IF numContadores > 0 THEN
             SELECT id, contador + 1, codContador INTO idCont, cont2, prefijo
                FROM contadores
                WHERE estado = getEstado('A')
                  AND establecimiento = new.establecimiento
                  AND tipoContador = new.tipoDocumentoFinal;
        ELSE
            INSERT INTO contadores
            (codContador, establecimiento, contador, contador_real_establecimiento, estado, tipoContador, usuario)
            VALUES (
                CONCAT(getPrefijoContadorByName(new.tipoDocumentoFinal ),new.establecimiento),
                new.establecimiento,
                1,
                1,
                getEstado('A'),
                new.tipoDocumentoFinal,
                1
            );

            SELECT id, contador + 1, codContador INTO idCont, cont2, prefijo
            FROM contadores
            WHERE estado = getEstado('A')
              AND establecimiento = new.establecimiento
              AND tipoContador = new.tipoDocumentoFinal;
        END IF;

          SET idFinalEstablecido = CONCAT(TRIM(prefijo), '-', cont2);


        SET SQL_SAFE_UPDATES = 0;
        UPDATE contadores
        SET contador = contador + 1,
            contador_real_establecimiento = contador_real_establecimiento + 1
        WHERE id = idCont;
        SET SQL_SAFE_UPDATES = 1;


        SET new.idConsecutivo = idCont;
        SET new.idDocumentoFinal = idFinalEstablecido;
END//
DELIMITER ;

SET SESSION sql_mode='NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION'; SET NAMES utf8mb4 COLLATE utf8mb4_general_ci;
DELIMITER //
CREATE OR REPLACE DEFINER={{DEFINER_OBJETOS_QA}} TRIGGER `documentos_BEFORE_UPDATE` BEFORE UPDATE ON `documentos` FOR EACH ROW PRECEDES documentos_compra_guard_before_update BEGIN
    DECLARE _id_cierre_activo INT;
    DECLARE _id_cierre_p_activo INT;
    DECLARE cont2 INT;
    DECLARE _id_medio_pago_efectivo INT;
    DECLARE _id_establecimiento INT;
    DECLARE prefijo VARCHAR(45);
    DECLARE idFinalEstablecido VARCHAR(45);
    DECLARE idCont INT;
    DECLARE _nom_tip_documento VARCHAR(45);
    DECLARE numContadores INT;
    DECLARE auxIdTipDoc INT;
    declare _salidaDeEfectivo decimal(16,2);
    declare UVT decimal(16,2);
    declare BASERET decimal(16,2);
    declare PORCRETCOMPRA decimal(16,2);
    declare PORCRETVENTA  decimal(16,2);
    set _salidaDeEfectivo = 0;
    set _id_establecimiento = old.establecimiento;

    INSERT INTO log_debug_trigger (mensaje)
VALUES (concat('Se activó el trigger BEFORE UPDATE en documentos. ' ,  new.tipoDocumentoFinal , old.tipoDocumentoFinal ));
   IF new.tipoDocumentoFinal = old.tipoDocumentoFinal THEN
    INSERT INTO log_debug_trigger (mensaje) VALUES ('es el mismo tipo de documento.');

   select  ( getParametroNumerico('CANT_UVT_BASE_RETEFUENTE') * getParametroNumerico('VLR_UVT') )  INTO   BASERET ;





        SET NEW.retefuente = 0 ;
        SET NEW.porc_retefuente = 0;
   IF getIdContadorByName('compra_activa') = new.tipoDocumentoFinal THEN
	 IF  (select count(0) from vw_mst_per_clientes where id = NEW.cliente and  retefuenteCompras =  true) > 0  AND
         BASERET <= NEW.valorTotal then
		select getParametroNumerico('VLR_RETEFUENTE_COMPRA') INTO PORCRETCOMPRA;
        IF PORCRETCOMPRA = 0 THEN
          SET PORCRETCOMPRA = 2.5;
        END IF;
        SET NEW.retefuente = (NEW.valorParcial - NEW.descuento) * ( PORCRETCOMPRA / 100 );
        SET NEW.porc_retefuente = PORCRETCOMPRA;
      END IF;
	else
       IF getIdContadorByName('EnBlanco') = new.tipoDocumentoFinal    THEN
           IF (select count(0) from vw_mst_per_clientes where id = NEW.cliente and  retefuentesVentas =  true) > 0  AND
               BASERET <= NEW.valorTotal then
				select getParametroNumerico('VLR_RETEFUENTE_VENTA') INTO PORCRETCOMPRA;
				IF PORCRETCOMPRA = 0 THEN
				  SET PORCRETCOMPRA = 2.5;
				END IF;
				SET NEW.retefuente = (NEW.valorParcial - NEW.descuento) * ( PORCRETCOMPRA / 100 );
				SET NEW.porc_retefuente = PORCRETCOMPRA;
			end if;
        end if;

	  if new.estadoFactura = 'E' and getIdContadorByName('comprobante_compras') = new.tipoDocumentoFinal THEN
	      IF  (select count(0) from vw_mst_per_clientes where id = NEW.cliente and  retefuenteCompras =  true) > 0  AND  BASERET <= NEW.valorTotal then
	    	select getParametroNumerico('VLR_RETEFUENTE_COMPRA') INTO PORCRETCOMPRA;
            IF PORCRETCOMPRA = 0 THEN
               SET PORCRETCOMPRA = 2.5;
            END IF;
            SET NEW.retefuente = (NEW.valorParcial - NEW.descuento) * ( PORCRETCOMPRA / 100 );
            SET NEW.porc_retefuente = PORCRETCOMPRA;
          END IF;
         set new.estadoFactura = 'A';
         set new.campo_info_5 = 'Editada';
      end if;
    END IF;


        SET NEW.valorTotal =  NEW.valorParcial - NEW.descuento + NEW.valorIVA - NEW.retefuente ;
   end if;


IF new.tipoDocumentoFinal != old.tipoDocumentoFinal THEN
 INSERT INTO log_debug_trigger (mensaje) VALUES (concat('no es el mismo tipo de documento.',new.tipoDocumentoFinal));
 INSERT INTO auditoria_documentos (
					id_documento, campo_modificado, valor_nuevo,  valor_anterior,usuario_modifico
				)
				VALUES (
					OLD.orden, 'ingreso a edicion ', new.tipoDocumentoFinal , old.tipoDocumentoFinal, CURRENT_USER()
				);
    if new.campo_info_5 = 'NO_FACTURABLE' and new.campo_info_6 <> ''  then
        set new.tipoDocumentoFinal = getIdContadorByName(new.campo_info_6);
    end if;

    set auxIdTipDoc = new.tipoDocumentoFinal ;


	IF getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal  or
       getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal  or
       getIdContadorByName('libranza') = new.tipoDocumentoFinal    THEN
            set auxIdTipDoc = getIdContadorByName('venta');
	end if;
    if   getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal   then
         set auxIdTipDoc = getIdContadorByName('remision');
    end if;

    IF auxIdTipDoc = getIdContadorByName('comprobante_compras') THEN
        SELECT id INTO _id_establecimiento FROM establecimiento
        WHERE id = NEW.establecimiento FOR UPDATE;
        SET idCont = NULL;
        SELECT id, contador + 1, codContador INTO idCont, cont2, prefijo
        FROM contadores
        WHERE estado = getEstado('A') AND establecimiento = NEW.establecimiento AND tipoContador = auxIdTipDoc
        FOR UPDATE;
        IF idCont IS NULL THEN
            SET prefijo = CONCAT(getPrefijoContadorByName(auxIdTipDoc), NEW.establecimiento);
            INSERT INTO contadores
                (codContador, establecimiento, contador, contador_real_establecimiento, estado, tipoContador, usuario)
            VALUES (prefijo, NEW.establecimiento, 1, 1, getEstado('A'), auxIdTipDoc, NEW.usuario);
            SET idCont = LAST_INSERT_ID();
            SET cont2 = 2;
        END IF;
    ELSE
    SELECT COUNT(0) INTO numContadores
        FROM contadores
        WHERE estado = getEstado('A')
          AND establecimiento = old.establecimiento
          AND tipoContador = auxIdTipDoc;

    IF numContadores > 0 THEN
            IF getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal  or
               getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal  or
               getIdContadorByName('libranza') = new.tipoDocumentoFinal
            THEN

                SELECT id, contador, codContador INTO idCont, cont2, prefijo
                FROM contadores
                WHERE estado = getEstado('A')
                  AND establecimiento = old.establecimiento
                  AND tipoContador = getIdContadorByName('venta');
            ELSE

               if   getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal   then
					 SELECT id, contador, codContador INTO idCont, cont2, prefijo
						FROM contadores
						WHERE estado = getEstado('A')
					  AND establecimiento = old.establecimiento
					  AND tipoContador =   getIdContadorByName('remision');
               else

					SELECT id, contador , codContador INTO idCont, cont2, prefijo
					FROM contadores
					WHERE estado = getEstado('A')
					  AND establecimiento = old.establecimiento
					  AND tipoContador = new.tipoDocumentoFinal;
              END IF;
           END IF;
        ELSE
            INSERT INTO auditoria_documentos (
					id_documento, campo_modificado, valor_anterior, valor_nuevo, usuario_modifico
				)
				VALUES (
					OLD.orden, 'Creacion contador', CONCAT(getPrefijoContadorByName(new.tipoDocumentoFinal ), old.establecimiento), new.tipoDocumentoFinal, CURRENT_USER()
				);
            INSERT INTO contadores
            (codContador, establecimiento, contador, contador_real_establecimiento, estado, tipoContador, usuario)
            VALUES (
                CONCAT(getPrefijoContadorByName(new.tipoDocumentoFinal ), old.establecimiento),
                old.establecimiento,
                1,
                1,
                getEstado('A'),
                new.tipoDocumentoFinal,
                new.usuario
            );

            SELECT id, contador , codContador INTO idCont, cont2, prefijo
            FROM contadores
            WHERE estado = getEstado('A')
              AND establecimiento = old.establecimiento
              AND tipoContador = new.tipoDocumentoFinal;
        END IF;
    END IF;

        SET idFinalEstablecido = CONCAT(TRIM(prefijo), '-', cont2);

        SET SQL_SAFE_UPDATES = 0;
        UPDATE contadores
        SET contador = contador + 1,
            contador_real_establecimiento = contador_real_establecimiento + 1
        WHERE id = idCont;
        SET SQL_SAFE_UPDATES = 1;

        SET new.idConsecutivo = idCont;
        SET new.idDocumentoFinal = idFinalEstablecido;

    if  new.caja > 0 then
           SET _id_cierre_activo = getIdCierreDeCajaActivo(new.caja);
		   SET new.id_cierre_caja = _id_cierre_activo;
		   SET _id_cierre_p_activo = getIdCierreDeCajaParcialActivo(new.usuario);
		   IF _id_cierre_p_activo = 0 THEN
				INSERT INTO corte_de_caja_parcial
				(usuario_apertura, fecha_apertura, base, sub_total_venta, total_iva, total_descuento, total_venta, efectivo, id_cierre_total)
				VALUES (new.usuario, NOW(), 0, 0, 0, 0, 0, 0, _id_cierre_activo);
				SET _id_cierre_p_activo = getIdCierreDeCajaParcialActivo(new.usuario);
			END IF;
		   SET new.id_cierre_caja_p = _id_cierre_p_activo;




      IF getIdContadorByName('venta') = new.tipoDocumentoFinal OR
           getIdContadorByName('venta_por_domicilio') = new.tipoDocumentoFinal
        THEN
            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento),
                ingresoEfectivo =  (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento) ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
        END IF;

      IF getIdContadorByName('remision') = new.tipoDocumentoFinal     THEN
            SET SQL_SAFE_UPDATES = 0;
            set  new.valorParcial = new.valorParcial + new.valorIVA ;
            set   new.valorIVA = 0 ;
            UPDATE corte_de_caja
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento),
                ingresoEfectivo =  (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento) ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
        END IF;

      if   getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal   then
            set  new.valorParcial = new.valorParcial + new.valorIVA ;
            set   new.valorIVA = 0 ;
      END IF;

      if   getIdContadorByName('cuentas_por_cobrar') = new.tipoDocumentoFinal  or
           getIdContadorByName('libranza') = new.tipoDocumentoFinal or
           getIdContadorByName('remision_cuentas_por_cobrar') = new.tipoDocumentoFinal  then

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento),
                creditos = (creditos + new.valorParcial - new.campo_auxiliar_1) ,
                corte_de_caja.ingresoEfectivo = (corte_de_caja.ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET sub_total_venta = (sub_total_venta + new.valorParcial),
                total_iva = (total_iva + new.valorIVA),
                total_descuento = (total_descuento + new.descuento),
                creditos =( creditos + new.valorParcial -  new.campo_auxiliar_1 ),
                corte_de_caja_parcial.ingresoEfectivo = (corte_de_caja_parcial.ingresoEfectivo +  new.campo_auxiliar_1 )
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
       end if;


      if    getIdContadorByName('RecaudosLibranza') = new.tipoDocumentoFinal  or
          getIdContadorByName('RecaudosCuentaXCobrar') = new.tipoDocumentoFinal    then
            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja
            SET  recaudos = (recaudos + new.valorParcial )  ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET recaudos = (recaudos + new.valorParcial) ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
       end if;
      if    getIdContadorByName('Recaudos') = new.tipoDocumentoFinal   then
            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja
            SET  recaudos_externos = (recaudos_externos + new.valorParcial )  ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET recaudos_externos = (recaudos_externos + new.valorParcial) ,
                ingresoEfectivo =( ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
       end if;
	  if    getIdContadorByName('Pagos') = new.tipoDocumentoFinal      then
            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja
            SET  pagos = (pagos + new.valorParcial)  ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_activo;
            SET SQL_SAFE_UPDATES = 1;

            SET SQL_SAFE_UPDATES = 0;
            UPDATE corte_de_caja_parcial
            SET pagos = (pagos + new.valorParcial) ,
                ingresoEfectivo = (ingresoEfectivo +  new.campo_auxiliar_1)
            WHERE id = _id_cierre_p_activo;
            SET SQL_SAFE_UPDATES = 1;
       end if;

	END IF;


         set _salidaDeEfectivo = coalesce((select sum(valorPagado) from documentos_pagos
         where idDocumento = old.orden and movimiento =   'O' ) ,0 );
		 set new.campo_auxiliar_1 = new.campo_auxiliar_1 - _salidaDeEfectivo ;
    END IF;
END//
DELIMITER ;

SET SESSION sql_mode = @codex_mode, character_set_client = @codex_charset,
    collation_connection = @codex_collation, character_set_results = @codex_results;
