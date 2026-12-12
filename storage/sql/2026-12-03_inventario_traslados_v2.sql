-- CANDIDATE ONLY. Not executed.
-- Preconditions:
--   * Run 2026-12-03_validar_inventario_traslados.sql and resolve every blocker.
--   * The blocking guard below currently accepts MariaDB 11.x only.
--     MySQL and other MariaDB versions are not certified by this candidate.
--   * inv_bodegas, inv_mst_producto and inv_mst_producto_existencias are InnoDB.
--   * No duplicate (id_producto, id_bodega) stock pairs.
--   * No pre-existing target tables with incompatible definitions.
-- DDL statements commit implicitly. Apply in a maintenance window, one statement
-- at a time. This candidate is not atomic. After partial DDL, the guard blocks
-- rerun whenever any target table exists; inspect SHOW CREATE and resume only
-- from the exact failed statement under a separately approved runbook. Never
-- drop partially created objects automatically.
--
-- REQUIRED EXECUTION MODE: use a SQL client that aborts the script on any SQL
-- error (for the MariaDB mysql client, do not use --force; use
-- --abort-source-on-error when sourcing this file). The guard raises SQLSTATE
-- 45000 on any blocker. If the client stops at that error, no migration DDL
-- below has run. If it does not stop, this script is not safe to apply.

DELIMITER $$

CREATE PROCEDURE sp_guard_inventario_traslados_v2_20261203()
guard_block: BEGIN
    DECLARE v_count BIGINT DEFAULT 0;
    DECLARE v_unique_index_count BIGINT DEFAULT 0;

    IF DATABASE() IS NULL THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: no hay una base de datos seleccionada';
    END IF;

    IF @@version_comment NOT LIKE '%MariaDB%' OR VERSION() NOT LIKE '11.%' THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: validar esta candidata especificamente en MariaDB 11.x';
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
          'inv_bodegas',
          'inv_mst_producto',
          'inv_mst_producto_existencias'
      )
      AND ENGINE = 'InnoDB';

    IF v_count <> 3 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: faltan tablas requeridas o no todas son InnoDB';
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM (
        SELECT id_producto, id_bodega
        FROM inv_mst_producto_existencias
        GROUP BY id_producto, id_bodega
        HAVING COUNT(*) > 1
    ) AS duplicates;

    IF v_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: hay pares producto/bodega duplicados';
    END IF;

    SELECT
        (SELECT COUNT(*)
         FROM inv_mst_producto_existencias AS e
         LEFT JOIN inv_mst_producto AS p ON p.id = e.id_producto
         WHERE p.id IS NULL)
        +
        (SELECT COUNT(*)
         FROM inv_mst_producto_existencias AS e
         LEFT JOIN inv_bodegas AS b ON b.id = e.id_bodega
         WHERE b.id IS NULL)
    INTO v_count;

    IF v_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: hay existencias huerfanas';
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM information_schema.COLUMNS AS b
    JOIN information_schema.COLUMNS AS e
      ON e.TABLE_SCHEMA = b.TABLE_SCHEMA
     AND e.TABLE_NAME = 'inv_mst_producto_existencias'
     AND e.COLUMN_NAME = 'id_bodega'
    WHERE b.TABLE_SCHEMA = DATABASE()
      AND b.TABLE_NAME = 'inv_bodegas'
      AND b.COLUMN_NAME = 'id'
      AND b.DATA_TYPE = 'bigint'
      AND e.DATA_TYPE = 'bigint'
      AND LOCATE('unsigned', LOWER(b.COLUMN_TYPE)) = 0
      AND LOCATE('unsigned', LOWER(e.COLUMN_TYPE)) = 0;

    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: tipo o signedness de bodega incompatible';
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'inv_mst_producto'
      AND COLUMN_NAME = 'id'
      AND DATA_TYPE = 'varchar'
      AND CHARACTER_MAXIMUM_LENGTH = 10
      AND CHARACTER_SET_NAME = 'latin1'
      AND COLLATION_NAME = 'latin1_swedish_ci';

    IF v_count <> 1 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: tipo/charset/collation de producto no coincide con V2';
    END IF;

    SELECT COUNT(*)
    INTO v_count
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
          'inv_traslado_bodegas',
          'inv_traslado_bodegas_detalle',
          'inv_traslado_bodegas_historial'
      );

    IF v_count > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: existe una tabla objetivo; inspeccionar posible DDL parcial';
    END IF;

    SELECT COUNT(*)
    INTO v_unique_index_count
    FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'inv_mst_producto_existencias'
          AND NON_UNIQUE = 0
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            IN ('id_producto,id_bodega', 'id_bodega,id_producto')
    ) AS existing_unique_indexes;

    SELECT COUNT(*)
    INTO v_count
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'inv_mst_producto_existencias'
      AND INDEX_NAME = 'uq_inv_existencia_producto_bodega';

    IF v_count > 0 AND v_unique_index_count = 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Bloqueado: nombre de indice objetivo ocupado por otra definicion';
    END IF;
END$$

DELIMITER ;

CALL sp_guard_inventario_traslados_v2_20261203();
DROP PROCEDURE sp_guard_inventario_traslados_v2_20261203;

SET @has_unique_producto_bodega = (
    SELECT COUNT(*) > 0
    FROM (
        SELECT INDEX_NAME
        FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE()
          AND TABLE_NAME = 'inv_mst_producto_existencias'
          AND NON_UNIQUE = 0
        GROUP BY INDEX_NAME
        HAVING GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)
            IN ('id_producto,id_bodega', 'id_bodega,id_producto')
    ) AS unique_stock_indexes
);

SET @stock_index_ddl = IF(
    @has_unique_producto_bodega,
    'SELECT ''Unique product/bodega index already exists'' AS migration_status',
    'ALTER TABLE inv_mst_producto_existencias ADD UNIQUE KEY uq_inv_existencia_producto_bodega (id_producto, id_bodega)'
);
PREPARE stock_index_statement FROM @stock_index_ddl;
EXECUTE stock_index_statement;
DEALLOCATE PREPARE stock_index_statement;

CREATE TABLE IF NOT EXISTS inv_traslado_bodegas (
    id BIGINT NOT NULL AUTO_INCREMENT,
    numero VARCHAR(32) NOT NULL,
    id_bodega_origen BIGINT NOT NULL,
    id_bodega_destino BIGINT NOT NULL,
    descripcion VARCHAR(500) NOT NULL,
    observaciones TEXT NULL,
    estado ENUM('BORRADOR', 'EN_TRANSITO', 'RECIBIDO', 'CANCELADO')
        NOT NULL DEFAULT 'BORRADOR',
    request_id CHAR(36) NOT NULL,
    usuario_creacion BIGINT NOT NULL,
    fecha_creacion DATETIME NOT NULL,
    usuario_despacho BIGINT NULL,
    fecha_despacho DATETIME NULL,
    usuario_recepcion BIGINT NULL,
    fecha_recepcion DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_traslado_numero (numero),
    UNIQUE KEY uq_inv_traslado_request (request_id),
    KEY ix_inv_traslado_estado_fecha (estado, fecha_creacion),
    KEY ix_inv_traslado_bodegas (id_bodega_origen, id_bodega_destino),
    CONSTRAINT chk_inv_traslado_bodegas_distintas
        CHECK (id_bodega_origen <> id_bodega_destino),
    CONSTRAINT chk_inv_traslado_descripcion
        CHECK (CHAR_LENGTH(TRIM(descripcion)) > 0),
    CONSTRAINT fk_inv_traslado_bodega_origen
        FOREIGN KEY (id_bodega_origen) REFERENCES inv_bodegas (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_traslado_bodega_destino
        FOREIGN KEY (id_bodega_destino) REFERENCES inv_bodegas (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE IF NOT EXISTS inv_traslado_bodegas_detalle (
    id BIGINT NOT NULL AUTO_INCREMENT,
    id_traslado BIGINT NOT NULL,
    id_producto VARCHAR(10) CHARACTER SET latin1 COLLATE latin1_swedish_ci NOT NULL,
    cantidad DECIMAL(10,2) NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_inv_traslado_producto (id_traslado, id_producto),
    CONSTRAINT chk_inv_traslado_cantidad_positiva
        CHECK (cantidad > 0),
    CONSTRAINT fk_inv_traslado_detalle_encabezado
        FOREIGN KEY (id_traslado) REFERENCES inv_traslado_bodegas (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT fk_inv_traslado_detalle_producto
        FOREIGN KEY (id_producto) REFERENCES inv_mst_producto (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

CREATE TABLE IF NOT EXISTS inv_traslado_bodegas_historial (
    id BIGINT NOT NULL AUTO_INCREMENT,
    id_traslado BIGINT NOT NULL,
    estado_anterior ENUM('BORRADOR', 'EN_TRANSITO', 'RECIBIDO', 'CANCELADO') NULL,
    estado_nuevo ENUM('BORRADOR', 'EN_TRANSITO', 'RECIBIDO', 'CANCELADO') NOT NULL,
    usuario BIGINT NOT NULL,
    fecha DATETIME NOT NULL,
    observaciones TEXT NULL,
    PRIMARY KEY (id),
    KEY ix_inv_traslado_historial (id_traslado, fecha, id),
    CONSTRAINT fk_inv_traslado_historial_encabezado
        FOREIGN KEY (id_traslado) REFERENCES inv_traslado_bodegas (id)
        ON UPDATE RESTRICT ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=latin1 COLLATE=latin1_swedish_ci;

-- Review this result after applying or resuming; IF NOT EXISTS does not prove
-- that an object already present has the expected definition.
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
      'inv_traslado_bodegas',
      'inv_traslado_bodegas_detalle',
      'inv_traslado_bodegas_historial'
  )
ORDER BY TABLE_NAME;

