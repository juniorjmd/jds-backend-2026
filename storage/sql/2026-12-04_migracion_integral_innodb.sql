-- FASE 3.2 — migracion candidata de motores.
-- Ejecutar solo en jds_carwash_test, MariaDB sofdla:3307, con
-- jds_phase3_test@127.0.0.1. No ejecutar contra jds_carwash.
-- ALTER TABLE hace commit implicito. No hay rollback global de este script.
-- El respaldo previo debe conservarse fuera del esquema.

DROP TEMPORARY TABLE IF EXISTS phase32_migration_guard;
CREATE TEMPORARY TABLE phase32_migration_guard (
    assertion TINYINT NOT NULL CHECK (assertion = 1)
) ENGINE=InnoDB;

INSERT INTO phase32_migration_guard (assertion)
SELECT IF(
    DATABASE() = 'jds_carwash_test'
    AND @@hostname = 'sofdla'
    AND @@port = 3307
    AND CURRENT_USER() LIKE 'jds_phase3_test@%',
    1,
    0
);

DELIMITER $$

CREATE OR REPLACE PROCEDURE phase32_convert_all_tables_innodb_20261204()
SQL SECURITY INVOKER
MODIFIES SQL DATA
BEGIN
    DECLARE v_done TINYINT DEFAULT 0;
    DECLARE v_table_name VARCHAR(64);
    DECLARE v_remaining INT DEFAULT 0;
    DECLARE v_active_connections INT DEFAULT 0;
    DECLARE v_external_references INT DEFAULT 0;

    DECLARE tables_to_convert CURSOR FOR
        SELECT TABLE_NAME
        FROM information_schema.TABLES
        WHERE TABLE_SCHEMA = 'jds_carwash_test'
          AND TABLE_TYPE = 'BASE TABLE'
          AND ENGINE <> 'InnoDB'
        ORDER BY TABLE_NAME;

    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_done = 1;

    IF DATABASE() <> 'jds_carwash_test'
       OR @@hostname <> 'sofdla'
       OR @@port <> 3307
       OR CURRENT_USER() NOT LIKE 'jds_phase3_test@%' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Entorno no autorizado; no se migro ninguna tabla';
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

    SELECT COUNT(*)
    INTO v_external_references
    FROM information_schema.VIEWS
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND LOWER(COALESCE(VIEW_DEFINITION, '')) LIKE '%jds_carwash.%';

    SELECT v_external_references + COUNT(*)
    INTO v_external_references
    FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = 'jds_carwash_test'
      AND ROUTINE_NAME <> 'phase32_convert_all_tables_innodb_20261204'
      AND LOWER(COALESCE(ROUTINE_DEFINITION, '')) LIKE '%jds_carwash.%';

    SELECT v_external_references + COUNT(*)
    INTO v_external_references
    FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = 'jds_carwash_test'
      AND LOWER(COALESCE(ACTION_STATEMENT, '')) LIKE '%jds_carwash.%';

    SELECT v_external_references + COUNT(*)
    INTO v_external_references
    FROM information_schema.EVENTS
    WHERE EVENT_SCHEMA = 'jds_carwash_test'
      AND LOWER(COALESCE(EVENT_DEFINITION, '')) LIKE '%jds_carwash.%';

    IF v_external_references <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Se detectaron referencias a jds_carwash; migracion abortada';
    END IF;

    SELECT CONCAT('ENGINE_BEFORE|', ENGINE, '|', COUNT(*)) AS migration_status
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_TYPE = 'BASE TABLE'
    GROUP BY ENGINE
    ORDER BY ENGINE;

    OPEN tables_to_convert;

    conversion_loop: LOOP
        FETCH tables_to_convert INTO v_table_name;

        IF v_done = 1 THEN
            LEAVE conversion_loop;
        END IF;

        SET @phase32_ddl = CONCAT(
            'ALTER TABLE `jds_carwash_test`.`',
            REPLACE(v_table_name, '`', '``'),
            '` ENGINE=InnoDB'
        );

        PREPARE phase32_ddl_statement FROM @phase32_ddl;
        EXECUTE phase32_ddl_statement;
        DEALLOCATE PREPARE phase32_ddl_statement;

        SELECT CONCAT('CONVERTED|', v_table_name, '|InnoDB') AS migration_status;
    END LOOP;

    CLOSE tables_to_convert;

    SELECT COUNT(*)
    INTO v_remaining
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = 'jds_carwash_test'
      AND TABLE_TYPE = 'BASE TABLE'
      AND ENGINE <> 'InnoDB';

    IF v_remaining <> 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Quedan tablas persistentes fuera de InnoDB';
    END IF;

    SELECT 'PASS|all persistent tables use InnoDB' AS migration_status;
END$$

DELIMITER ;

CALL phase32_convert_all_tables_innodb_20261204();

DROP PROCEDURE phase32_convert_all_tables_innodb_20261204;
DROP TEMPORARY TABLE phase32_migration_guard;
