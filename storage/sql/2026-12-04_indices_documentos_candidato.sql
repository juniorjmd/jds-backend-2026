-- FASE 3.2 — indices candidatos respaldados por benchmarks sinteticos.
-- Ejecutar solo en jds_carwash_test, MariaDB sofdla:3307, con
-- jds_phase3_test@127.0.0.1. No ejecutar contra jds_carwash.
-- El script es reejecutable; nunca elimina indices existentes.

DROP TEMPORARY TABLE IF EXISTS phase32_index_guard;
CREATE TEMPORARY TABLE phase32_index_guard (
    assertion TINYINT NOT NULL CHECK (assertion = 1)
) ENGINE=InnoDB;

INSERT INTO phase32_index_guard (assertion)
SELECT IF(
    DATABASE() = 'jds_carwash_test'
    AND @@hostname = 'sofdla'
    AND @@port = 3307
    AND CURRENT_USER() LIKE 'jds_phase3_test@%',
    1,
    0
);

DELIMITER $$

CREATE OR REPLACE PROCEDURE phase32_apply_document_indexes_20261204()
SQL SECURITY INVOKER
MODIFIES SQL DATA
BEGIN
    DECLARE v_active_connections INT DEFAULT 0;
    DECLARE v_index_count INT DEFAULT 0;
    DECLARE v_index_columns VARCHAR(255) DEFAULT NULL;

    IF DATABASE() <> 'jds_carwash_test'
       OR @@hostname <> 'sofdla'
       OR @@port <> 3307
       OR CURRENT_USER() NOT LIKE 'jds_phase3_test@%' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Entorno no autorizado; indices no aplicados';
    END IF;

    SELECT COUNT(*)
    INTO v_active_connections
    FROM information_schema.PROCESSLIST
    WHERE DB = 'jds_carwash_test'
      AND ID <> CONNECTION_ID();

    IF v_active_connections <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Hay conexiones activas en jds_carwash_test';
    END IF;

    SELECT COUNT(*), GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    INTO v_index_count, v_index_columns
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME = 'documentos'
      AND INDEX_NAME = 'ix_documentos_numero';

    IF v_index_count > 0 AND v_index_columns <> 'idDocumentoFinal' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ix_documentos_numero existe con definicion incompatible';
    ELSEIF v_index_count = 0 THEN
        SET @phase32_ddl = 'CREATE INDEX ix_documentos_numero ON jds_carwash_test.documentos (idDocumentoFinal)';
        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;
        SELECT 'CREATED|documentos|ix_documentos_numero';
    ELSE
        SELECT 'SKIPPED|documentos|ix_documentos_numero|already-compatible';
    END IF;

    SELECT COUNT(*), GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    INTO v_index_count, v_index_columns
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME = 'documentos'
      AND INDEX_NAME = 'ix_documentos_tipo_fecha_orden';

    IF v_index_count > 0 AND v_index_columns <> 'tipoDocumentoFinal,fecha,orden' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ix_documentos_tipo_fecha_orden existe con definicion incompatible';
    ELSEIF v_index_count = 0 THEN
        SET @phase32_ddl = 'CREATE INDEX ix_documentos_tipo_fecha_orden ON jds_carwash_test.documentos (tipoDocumentoFinal, fecha, orden)';
        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;
        SELECT 'CREATED|documentos|ix_documentos_tipo_fecha_orden';
    ELSE
        SELECT 'SKIPPED|documentos|ix_documentos_tipo_fecha_orden|already-compatible';
    END IF;

    SELECT COUNT(*), GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    INTO v_index_count, v_index_columns
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME = 'documentos'
      AND INDEX_NAME = 'ix_documentos_fecha_orden';

    IF v_index_count > 0 AND v_index_columns <> 'fecha,orden' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ix_documentos_fecha_orden existe con definicion incompatible';
    ELSEIF v_index_count = 0 THEN
        SET @phase32_ddl = 'CREATE INDEX ix_documentos_fecha_orden ON jds_carwash_test.documentos (fecha, orden)';
        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;
        SELECT 'CREATED|documentos|ix_documentos_fecha_orden';
    ELSE
        SELECT 'SKIPPED|documentos|ix_documentos_fecha_orden|already-compatible';
    END IF;

    SELECT COUNT(*), GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    INTO v_index_count, v_index_columns
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME = 'documentos'
      AND INDEX_NAME = 'ix_documentos_cliente_orden';

    IF v_index_count > 0 AND v_index_columns <> 'cliente,orden' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ix_documentos_cliente_orden existe con definicion incompatible';
    ELSEIF v_index_count = 0 THEN
        SET @phase32_ddl = 'CREATE INDEX ix_documentos_cliente_orden ON jds_carwash_test.documentos (cliente, orden)';
        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;
        SELECT 'CREATED|documentos|ix_documentos_cliente_orden';
    ELSE
        SELECT 'SKIPPED|documentos|ix_documentos_cliente_orden|already-compatible';
    END IF;

    SELECT COUNT(*), GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',')
    INTO v_index_count, v_index_columns
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_NAME = 'documentos_listado_productos'
      AND INDEX_NAME = 'ix_documentos_listado_orden';

    IF v_index_count > 0 AND v_index_columns <> 'orden' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'ix_documentos_listado_orden existe con definicion incompatible';
    ELSEIF v_index_count = 0 THEN
        SET @phase32_ddl = 'CREATE INDEX ix_documentos_listado_orden ON jds_carwash_test.documentos_listado_productos (orden)';
        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;
        SELECT 'CREATED|documentos_listado_productos|ix_documentos_listado_orden';
    ELSE
        SELECT 'SKIPPED|documentos_listado_productos|ix_documentos_listado_orden|already-compatible';
    END IF;
END$$

DELIMITER ;

CALL phase32_apply_document_indexes_20261204();

DROP PROCEDURE phase32_apply_document_indexes_20261204;
DROP TEMPORARY TABLE phase32_index_guard;
