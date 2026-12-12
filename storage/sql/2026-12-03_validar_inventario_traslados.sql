-- READ-ONLY preflight for 2026-12-03_inventario_traslados_v2.sql.
-- Run against the intended database and save every result set.
-- Do not apply the migration unless all blockers are resolved.

-- 1) Server/version/collation context. CHECK enforcement requires
-- MySQL >= 8.0.16 or MariaDB >= 10.2.1.
SELECT
    DATABASE() AS base_actual,
    VERSION() AS version_servidor,
    @@version_comment AS distribucion,
    @@sql_mode AS sql_mode,
    @@default_storage_engine AS motor_predeterminado,
    @@character_set_database AS charset_base,
    @@collation_database AS collation_base;

-- 2) Engines of the existing tables used by the transfer workflow.
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION, CREATE_OPTIONS
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
      'inv_bodegas',
      'inv_mst_producto',
      'inv_mst_producto_existencias',
      'inv_inventario',
      'inv_inventario_ingreso_aplicado',
      'inv_inventario_ingreso_auxiliar'
  )
ORDER BY TABLE_NAME;

-- 3) Exact FK and stock-key column definitions, including signedness,
-- character set and collation where applicable.
SELECT
    TABLE_NAME,
    COLUMN_NAME,
    COLUMN_TYPE,
    IS_NULLABLE,
    CHARACTER_SET_NAME,
    COLLATION_NAME,
    EXTRA
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND (
      (TABLE_NAME = 'inv_bodegas' AND COLUMN_NAME = 'id')
      OR (TABLE_NAME = 'inv_mst_producto' AND COLUMN_NAME = 'id')
      OR (TABLE_NAME = 'inv_mst_producto_existencias'
          AND COLUMN_NAME IN ('id_producto', 'id_bodega', 'cant_actual'))
  )
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 4) Duplicates block creation of uq_inv_existencia_producto_bodega.
SELECT id_producto, id_bodega, COUNT(*) AS filas
FROM inv_mst_producto_existencias
GROUP BY id_producto, id_bodega
HAVING COUNT(*) > 1
ORDER BY filas DESC, id_producto, id_bodega;

-- 5) Stock references that do not resolve to existing products/bodegas.
SELECT COUNT(*) AS stock_sin_producto
FROM inv_mst_producto_existencias e
LEFT JOIN inv_mst_producto p ON p.id = e.id_producto
WHERE p.id IS NULL;

SELECT COUNT(*) AS stock_sin_bodega
FROM inv_mst_producto_existencias e
LEFT JOIN inv_bodegas b ON b.id = e.id_bodega
WHERE b.id IS NULL;

-- The stock table allows 255-character product codes while the product
-- primary key is VARCHAR(10). Investigate any longer values before rollout.
SELECT COUNT(*) AS codigos_producto_mayores_a_10
FROM inv_mst_producto_existencias
WHERE CHAR_LENGTH(id_producto) > 10;

-- 6) Existing indexes on the stock table. Check whether an equivalent
-- unique (id_producto, id_bodega) key already exists before adding one.
SELECT
    INDEX_NAME,
    NON_UNIQUE,
    GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS columnas
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'inv_mst_producto_existencias'
GROUP BY INDEX_NAME, NON_UNIQUE
ORDER BY INDEX_NAME;

-- 7) Target-name collisions. Any existing object needs manual inspection;
-- do not treat IF NOT EXISTS as proof that its definition is compatible.
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN (
      'inv_traslado_bodegas',
      'inv_traslado_bodegas_detalle',
      'inv_traslado_bodegas_historial'
  )
ORDER BY TABLE_NAME;

-- 8) Search for existing inventory movement/transfer structures before
-- adding a new ledger. These names are candidates for manual semantic review.
SELECT TABLE_NAME, ENGINE, TABLE_COMMENT
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_TYPE = 'BASE TABLE'
  AND (
      TABLE_NAME LIKE '%mov%'
      OR TABLE_NAME LIKE '%kardex%'
      OR TABLE_NAME LIKE '%traslad%'
      OR TABLE_NAME LIKE '%inventario%'
      OR TABLE_NAME LIKE '%stock%'
  )
ORDER BY TABLE_NAME;

-- 9) Bodega-to-branch/company columns and declared FK relationships.
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'inv_bodegas'
  AND COLUMN_NAME REGEXP 'sucursal|empresa|tenant|compania'
ORDER BY ORDINAL_POSITION;

SELECT
    TABLE_NAME,
    COLUMN_NAME,
    REFERENCED_TABLE_NAME,
    REFERENCED_COLUMN_NAME,
    CONSTRAINT_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE()
  AND (
      TABLE_NAME = 'inv_bodegas'
      OR REFERENCED_TABLE_NAME = 'inv_bodegas'
  )
  AND REFERENCED_TABLE_NAME IS NOT NULL
ORDER BY TABLE_NAME, CONSTRAINT_NAME, ORDINAL_POSITION;

-- 10) Existing triggers on stock table; review for writes that bypass
-- the proposed transaction and unique-key assumptions.
SELECT TRIGGER_NAME, ACTION_TIMING, EVENT_MANIPULATION, ACTION_STATEMENT
FROM information_schema.TRIGGERS
WHERE TRIGGER_SCHEMA = DATABASE()
  AND EVENT_OBJECT_TABLE = 'inv_mst_producto_existencias'
ORDER BY TRIGGER_NAME;

-- 11) Installed routine definition, if visible to the executing account.
SELECT ROUTINE_NAME, ROUTINE_TYPE, SQL_DATA_ACCESS, SECURITY_TYPE, ROUTINE_DEFINITION
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND ROUTINE_NAME IN (
      'sp_cerrar_inventario',
      'sp_trasladar_Producto',
      'sp_devolver_producto',
      'sp_devolver_producto_cotizacion',
      'sp_devolver_producto_devolucion',
      'sp_devolver_producto_nota_debito'
  );

-- 12) Authorization model used by the PHP backend. This verifies metadata
-- only; inspect the view definition separately if its relationships differ.
SELECT TABLE_NAME, TABLE_TYPE, ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('rel_usuario_cajas', 'cajas', 'vw_cajas', 'sucursales')
ORDER BY TABLE_NAME;

SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('rel_usuario_cajas', 'cajas', 'vw_cajas', 'sucursales')
  AND COLUMN_NAME REGEXP 'usuario|caja|bodega|establecimiento|sucursal|empresa|tenant|database'
ORDER BY TABLE_NAME, ORDINAL_POSITION;

-- 13) Other stock-mutating routines and triggers require manual review.
-- Do not infer safety from a routine's name or from this list alone.
SELECT ROUTINE_NAME, ROUTINE_TYPE, SQL_DATA_ACCESS, SECURITY_TYPE, ROUTINE_DEFINITION
FROM information_schema.ROUTINES
WHERE ROUTINE_SCHEMA = DATABASE()
  AND ROUTINE_DEFINITION LIKE '%inv_mst_producto_existencias%'
ORDER BY ROUTINE_NAME;

