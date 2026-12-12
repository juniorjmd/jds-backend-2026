-- FASE 3.3.1 - Idempotencia persistente de compras
-- SOLO: jds_carwash_test en 127.0.0.1:3307.
-- Este archivo no contiene COMMIT, ROLLBACK ni START TRANSACTION.
-- El ejecutor externo debe ejecutar el preflight antes de enviar estas sentencias.

CREATE TABLE IF NOT EXISTS documentos_compra_aplicaciones (
    id INT NOT NULL AUTO_INCREMENT,
    id_documento INT NOT NULL,
    revision INT NOT NULL DEFAULT 1,
    request_id VARCHAR(128) NOT NULL,
    content_hash CHAR(64) NOT NULL,
    estado ENUM('PENDIENTE','APLICADA','REVERSADA','FALLIDA') NOT NULL DEFAULT 'PENDIENTE',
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
    IN p_revision INT,
    OUT p_result INT,
    OUT p_message VARCHAR(255)
)
main_block: BEGIN
    DECLARE v_request_id VARCHAR(128);
    DECLARE v_hash CHAR(64);
    DECLARE v_revision INT;
    DECLARE v_existing_hash CHAR(64);
    DECLARE v_existing_document_id INT;
    DECLARE v_existing_document_hash CHAR(64);
    DECLARE v_existing_state VARCHAR(20);
    DECLARE v_request_count INT DEFAULT 0;
    DECLARE v_document_count INT DEFAULT 0;

    SET p_result = 100;
    SET p_message = 'Compra procesada';

    IF p_id_documento <= 0 THEN
        SET p_result = 422;
        SET p_message = 'Documento de compra invalido';
        LEAVE main_block;
    END IF;

    SELECT COUNT(*) INTO v_request_count
    FROM documentos
    WHERE orden = p_id_documento
    FOR UPDATE;

    IF v_request_count = 0 THEN
        SET p_result = 404;
        SET p_message = 'Documento de compra inexistente';
        LEAVE main_block;
    END IF;

    SET v_request_id = NULLIF(TRIM(p_request_id), '');
    IF v_request_id IS NULL THEN
        SET p_result = 422;
        SET p_message = 'request_id requerido';
        LEAVE main_block;
    END IF;

    SET v_hash = LOWER(TRIM(p_content_hash));
    IF v_hash NOT REGEXP '^[0-9a-f]{64}$' THEN
        SET p_result = 422;
        SET p_message = 'content_hash canonico invalido';
        LEAVE main_block;
    END IF;

    SET v_revision = COALESCE(p_revision, 1);
    IF v_revision <= 0 THEN
        SET v_revision = 1;
    END IF;

    SELECT id_documento, content_hash, estado
    INTO v_existing_document_id, v_existing_hash, v_existing_state
    FROM documentos_compra_aplicaciones
    WHERE request_id = v_request_id
    LIMIT 1;

    IF v_existing_hash IS NOT NULL THEN
        IF v_existing_document_id <> p_id_documento THEN
            SET p_result = 409;
            SET p_message = 'request_id ya usado para otro documento';
            LEAVE main_block;
        END IF;
        IF v_existing_hash <> v_hash THEN
            SET p_result = 409;
            SET p_message = 'request_id ya usado con contenido distinto';
            LEAVE main_block;
        END IF;

        IF v_existing_state = 'APLICADA' THEN
            SET p_result = 100;
            SET p_message = 'Solicitud ya aplicada; efectos no repetidos';
            LEAVE main_block;
        END IF;

        IF v_existing_state = 'REVERSADA' THEN
            SET p_result = 409;
            SET p_message = 'Solicitud reversada; iniciar una revision nueva';
            LEAVE main_block;
        END IF;

        SET p_result = 409;
        SET p_message = 'Solicitud no disponible para reaplicacion';
        LEAVE main_block;
    END IF;

    SELECT COUNT(*), MAX(content_hash)
    INTO v_document_count, v_existing_document_hash
    FROM documentos_compra_aplicaciones
    WHERE id_documento = p_id_documento
      AND revision = v_revision
      AND estado = 'APLICADA';

    IF v_document_count > 0 THEN
        IF v_existing_document_hash <> v_hash THEN
            SET p_result = 409;
            SET p_message = 'Compra aplicada con contenido distinto; use reversión autorizada';
        ELSE
            SET p_result = 100;
            SET p_message = 'Compra ya aplicada; efectos no repetidos';
        END IF;
        LEAVE main_block;
    END IF;

    INSERT INTO documentos_compra_aplicaciones (
        id_documento, revision, request_id, content_hash, estado,
        id_usuario, fecha_aplicacion
    ) VALUES (
        p_id_documento, v_revision, v_request_id, v_hash, 'PENDIENTE',
        p_usuario, NULL
    );

    CALL sp_generar_movimientos_cuenta_inventario_compra(p_id_documento);

    UPDATE documentos_compra_aplicaciones
    SET estado = 'APLICADA',
        fecha_aplicacion = NOW(),
        id_usuario = p_usuario
    WHERE id_documento = p_id_documento
      AND revision = v_revision
      AND request_id = v_request_id;

    SET p_result = 100;
    SET p_message = 'Compra aplicada de forma idempotente';
END main_block$$
DELIMITER ;
