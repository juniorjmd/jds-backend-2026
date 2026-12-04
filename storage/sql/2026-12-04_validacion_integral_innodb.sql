-- FASE 3.2 — validacion de solo lectura posterior a la migracion.
-- Conectar exclusivamente a jds_carwash_test en MariaDB local, puerto 3307.
-- Este archivo contiene SELECT y SHOW; no crea ni modifica objetos o registros.

SELECT
    DATABASE() AS base_actual,
    @@hostname AS servidor,
    @@port AS puerto,
    VERSION() AS version,
    CURRENT_USER() AS usuario_actual,
    CASE
        WHEN DATABASE() = 'jds_carwash_test'
         AND @@port = 3307
         AND CURRENT_USER() LIKE 'jds_phase3_test@%'
        THEN 'ENTORNO_ESPERADO'
        ELSE 'DETENER_REVISION'
    END AS verificacion_entorno;

SELECT
    COUNT(*) AS tablas_persistentes,
    SUM(ENGINE = 'InnoDB') AS tablas_innodb,
    SUM(ENGINE IS NULL OR ENGINE <> 'InnoDB') AS tablas_fuera_de_innodb
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'jds_carwash_test'
  AND TABLE_TYPE = 'BASE TABLE';

SELECT
    TABLE_NAME,
    ENGINE
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'jds_carwash_test'
  AND TABLE_TYPE = 'BASE TABLE'
  AND (ENGINE IS NULL OR ENGINE <> 'InnoDB')
ORDER BY TABLE_NAME;

SHOW VARIABLES LIKE 'default_storage_engine';

SELECT
    TABLE_NAME,
    INDEX_NAME,
    GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX SEPARATOR ',') AS columnas,
    NON_UNIQUE
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = 'jds_carwash_test'
  AND (
      (TABLE_NAME = 'documentos' AND INDEX_NAME IN (
          'ix_documentos_numero',
          'ix_documentos_tipo_fecha_orden',
          'ix_documentos_fecha_orden',
          'ix_documentos_cliente_orden'
      ))
      OR
      (TABLE_NAME = 'documentos_listado_productos'
       AND INDEX_NAME = 'ix_documentos_listado_orden')
  )
GROUP BY TABLE_NAME, INDEX_NAME, NON_UNIQUE
ORDER BY TABLE_NAME, INDEX_NAME;

SHOW INDEX FROM jds_carwash_test.documentos;
SHOW INDEX FROM jds_carwash_test.documentos_listado_productos;
