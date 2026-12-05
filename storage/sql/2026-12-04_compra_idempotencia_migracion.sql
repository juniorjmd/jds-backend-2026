-- FASE 3.3 - Bloque A: idempotencia persistente de compras
-- Ejecutar exclusivamente en jds_carwash_test antes de una futura aprobacion.
-- Precondiciones verificables al inicio del script:
--   DATABASE() = jds_carwash_test
--   @@port = 3307
--   tablas: documentos, documentos_listado_productos,
--   tipos_de_documentos, cnt_operaciones, cnt_transacciones,
--   inv_mst_producto_existencias, inv_mst_producto
-- No contiene COMMIT, ROLLBACK ni START TRANSACTION.

DROP PROCEDURE IF EXISTS sp_phase33_compra_preflight;

DELIMITER $$
CREATE PROCEDURE sp_phase33_compra_preflight()
BEGIN
    DECLARE v_missing INT DEFAULT 0;

    IF DATABASE() <> 'jds_carwash_test' OR @@port <> 3307 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fase 3.3: migracion permitida solo en jds_carwash_test puerto 3307';
    END IF;

    SELECT COUNT(*)
    INTO v_missing
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME IN (
        'documentos',
        'documentos_listado_productos',
        'tipos_de_documentos',
        'cnt_operaciones',
        'cnt_transacciones',
        'inv_mst_producto_existencias',
        'inv_mst_producto'
      )
      HAVING COUNT(*) < 7;

    IF v_missing > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Fase 3.3: faltan tablas precondicionantes';
    END IF;
END$$
DELIMITER ;

CALL sp_phase33_compra_preflight();
DROP PROCEDURE sp_phase33_compra_preflight;

CREATE TABLE IF NOT EXISTS documentos_compra_aplicaciones (
    id INT NOT NULL AUTO_INCREMENT,
    id_documento INT NOT NULL,
    revision INT NOT NULL DEFAULT 1,
    request_id VARCHAR(128) NOT NULL,
    content_hash CHAR(64) NOT NULL,
    estado ENUM('APLICADA','REVERSADA','FALLIDA') NOT NULL DEFAULT 'APLICADA',
    id_usuario INT NOT NULL,
    fecha_aplicacion DATETIME NULL,
    fecha_reversion DATETIME NULL,
    creado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    actualizado_en DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_compra_documento_revision (id_documento, revision),
    UNIQUE KEY uq_compra_request_id (request_id),
    KEY ix_compra_documento_estado (id_documento, estado),
    CONSTRAINT fk_compra_aplicacion_documento
        FOREIGN KEY (id_documento) REFERENCES documentos(orden)
) ENGINE=InnoDB;

DELIMITER $$
DROP PROCEDURE IF EXISTS sp_aplicar_compra_idempotente$$
CREATE PROCEDURE sp_aplicar_compra_idempotente(
    IN p_id_documento INT,
    IN p_request_id VARCHAR(128),
    IN p_content_hash CHAR(64),
    IN p_usuario INT,
    IN p_revision INT
)
BEGIN
    DECLARE v_request_id VARCHAR(128);
    DECLARE v_hash CHAR(64);
    DECLARE v_revision INT;
    DECLARE v_existing_request_hash CHAR(64);
    DECLARE v_existing_document_hash CHAR(64);
    DECLARE v_existing_state VARCHAR(20);
    DECLARE v_request_count INT DEFAULT 0;
    DECLARE v_document_count INT DEFAULT 0;

main_block: BEGIN
    IF p_id_documento <= 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Compra idempotente: documento invalido';
    END IF;

    SELECT COUNT(*) INTO v_request_count
    FROM documentos
    WHERE orden = p_id_documento
    FOR UPDATE;

    IF v_request_count = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Compra idempotente: documento inexistente';
    END IF;

    SET v_request_id = NULLIF(TRIM(p_request_id), '');
    IF v_request_id IS NULL THEN
        SET v_request_id = CONCAT('legacy-', p_id_documento, '-', COALESCE(p_revision, 1));
    END IF;

    SET v_hash = NULLIF(LOWER(TRIM(p_content_hash)), '');
    IF v_hash IS NULL THEN
        SELECT SHA2(
            GROUP_CONCAT(
                CONCAT_WS('|',
                    COALESCE(id, ''),
                    COALESCE(idProducto, ''),
                    COALESCE(cant_real_descontada, 0),
                    COALESCE(presioVenta, 0),
                    COALESCE(presioSinIVa, 0),
                    COALESCE(porcent_iva, 0),
                    COALESCE(IVA, 0),
                    COALESCE(id_existencia, 0)
                )
                ORDER BY id
                SEPARATOR ';'
            ),
            256
        )
        INTO v_hash
        FROM documentos_listado_productos
        WHERE orden = p_id_documento
          AND estado_linea_venta = 'A';
    END IF;

    IF v_hash IS NULL THEN
        SET v_hash = SHA2(CONCAT('documento:', p_id_documento), 256);
    END IF;

    SET v_revision = COALESCE(p_revision, 1);
    IF v_revision <= 0 THEN
        SET v_revision = 1;
    END IF;

    SELECT content_hash, estado
    INTO v_existing_request_hash, v_existing_state
    FROM documentos_compra_aplicaciones
    WHERE request_id = v_request_id
    LIMIT 1;

    IF v_existing_request_hash IS NOT NULL THEN
        IF v_existing_request_hash <> v_hash THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Compra idempotente: request_id ya usado con contenido distinto';
        END IF;

        SELECT 100 AS _result, 'Solicitud ya aplicada; efectos no repetidos' AS msg,
               p_id_documento AS documento, v_request_id AS request_id,
               v_revision AS revision;
        LEAVE main_block;
    END IF;

    SELECT COUNT(*), MAX(content_hash), MAX(estado)
    INTO v_document_count, v_existing_document_hash, v_existing_state
    FROM documentos_compra_aplicaciones
    WHERE id_documento = p_id_documento
      AND revision = v_revision;

    IF v_document_count > 0 THEN
        IF v_existing_document_hash <> v_hash THEN
            SIGNAL SQLSTATE '45000'
                SET MESSAGE_TEXT = 'Compra ya aplicada con contenido distinto; use el flujo autorizado de reversión';
        END IF;

        SELECT 100 AS _result, 'Compra ya aplicada; efectos no repetidos' AS msg,
               p_id_documento AS documento, v_request_id AS request_id,
               v_revision AS revision;
        LEAVE main_block;
    END IF;

    INSERT INTO documentos_compra_aplicaciones (
        id_documento, revision, request_id, content_hash, estado,
        id_usuario, fecha_aplicacion
    ) VALUES (
        p_id_documento, v_revision, v_request_id, v_hash, 'APLICADA',
        p_usuario, NOW()
    );

    CALL sp_generar_movimientos_cuenta_inventario_compra(p_id_documento);

    UPDATE documentos_compra_aplicaciones
    SET estado = 'APLICADA',
        fecha_aplicacion = NOW(),
        id_usuario = p_usuario
    WHERE id_documento = p_id_documento
      AND revision = v_revision
      AND request_id = v_request_id;

    SELECT 100 AS _result, 'Compra aplicada de forma idempotente' AS msg,
           p_id_documento AS documento, v_request_id AS request_id,
           v_revision AS revision;
END main_block;
END$$
DELIMITER ;
