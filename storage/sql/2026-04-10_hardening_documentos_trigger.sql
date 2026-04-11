-- JDS Carwash
-- Hardening de funciones y diagnostico de datos que afectan los triggers de documentos.
-- Fecha: 2026-04-10
--
-- Objetivo:
-- 1. Hacer seguras las funciones que asumian una sola fila.
-- 2. Dejar consultas de diagnostico para detectar datos duplicados que aun pueden romper
--    los SELECT ... INTO del trigger documentos_BEFORE_UPDATE.
--
-- Uso recomendado:
-- 1. Ejecutar este script completo.
-- 2. Revisar el resultado de las consultas de diagnostico.
-- 3. Si los reportes de duplicados traen filas, limpiar esos datos antes de considerar
--    estable el trigger documentos_BEFORE_UPDATE.

-- =========================================================
-- Diagnostico rapido de datos riesgosos
-- =========================================================

SELECT
  'tipos_de_documentos_duplicados' AS check_name,
  TRIM(LOWER(nombre)) AS clave,
  COUNT(*) AS total,
  GROUP_CONCAT(id ORDER BY id) AS ids
FROM tipos_de_documentos
GROUP BY TRIM(LOWER(nombre))
HAVING COUNT(*) > 1;

SELECT
  'estado_registro_duplicados' AS check_name,
  TRIM(LOWER(estado)) AS clave,
  COUNT(*) AS total,
  GROUP_CONCAT(id ORDER BY id) AS ids
FROM estado_registro
GROUP BY TRIM(LOWER(estado))
HAVING COUNT(*) > 1;

SELECT
  'contadores_activos_duplicados' AS check_name,
  establecimiento,
  tipoContador,
  COUNT(*) AS total,
  GROUP_CONCAT(id ORDER BY id) AS ids
FROM contadores
WHERE estado = 1
GROUP BY establecimiento, tipoContador
HAVING COUNT(*) > 1;

SELECT
  'corte_de_caja_activo_duplicado' AS check_name,
  id_Caja,
  COUNT(*) AS total,
  GROUP_CONCAT(id ORDER BY id) AS ids
FROM corte_de_caja
WHERE COALESCE(fecha_cierre, 0) = 0
GROUP BY id_Caja
HAVING COUNT(*) > 1;

SELECT
  'corte_de_caja_parcial_activo_duplicado' AS check_name,
  usuario_apertura,
  COUNT(*) AS total,
  GROUP_CONCAT(id ORDER BY id) AS ids
FROM corte_de_caja_parcial
WHERE COALESCE(fecha_cierre, 0) = 0
GROUP BY usuario_apertura
HAVING COUNT(*) > 1;

-- =========================================================
-- Funciones blindadas contra "subquery returns more than 1 row"
-- =========================================================

DROP FUNCTION IF EXISTS getEstado;
CREATE FUNCTION getEstado(letra CHAR(10))
RETURNS INT
RETURN (
  SELECT COALESCE(MIN(id), 0)
  FROM estado_registro
  WHERE TRIM(LOWER(estado)) = TRIM(LOWER(letra))
);

DROP FUNCTION IF EXISTS getIdCierreDeCajaActivo;
CREATE FUNCTION getIdCierreDeCajaActivo(_id_caja INT)
RETURNS INT
RETURN (
  SELECT COALESCE(MIN(id), 0)
  FROM corte_de_caja
  WHERE id_Caja = _id_caja
    AND COALESCE(fecha_cierre, 0) = 0
);

DROP FUNCTION IF EXISTS getIdCierreDeCajaParcialActivo;
CREATE FUNCTION getIdCierreDeCajaParcialActivo(_id_usuario INT)
RETURNS INT
RETURN (
  SELECT COALESCE(MIN(id), 0)
  FROM corte_de_caja_parcial
  WHERE usuario_apertura = _id_usuario
    AND COALESCE(fecha_cierre, 0) = 0
);

DROP FUNCTION IF EXISTS getIdContadorByName;
CREATE FUNCTION getIdContadorByName(_NOMBRE CHAR(50))
RETURNS INT
RETURN (
  SELECT COALESCE(MIN(id), -1)
  FROM tipos_de_documentos
  WHERE TRIM(LOWER(nombre)) = TRIM(LOWER(_NOMBRE))
);

DROP FUNCTION IF EXISTS getIdTipoDocumentoPorNombre;
CREATE FUNCTION getIdTipoDocumentoPorNombre(_name VARCHAR(45))
RETURNS INT
RETURN (
  SELECT COALESCE(MIN(id), -1)
  FROM tipos_de_documentos
  WHERE TRIM(LOWER(nombre)) = TRIM(LOWER(_name))
);

-- =========================================================
-- Validaciones posteriores al parche
-- =========================================================

SELECT 'getEstado(A)' AS check_name, getEstado('A') AS result_value;
SELECT 'getEstado(I)' AS check_name, getEstado('I') AS result_value;
SELECT 'getIdContadorByName(eliminado)' AS check_name, getIdContadorByName('eliminado') AS result_value;
SELECT 'getIdTipoDocumentoPorNombre(eliminado)' AS check_name, getIdTipoDocumentoPorNombre('eliminado') AS result_value;

-- =========================================================
-- Limpieza guiada opcional
-- =========================================================
-- Estas consultas NO se ejecutan automaticamente. Son referencia para limpiar datos si
-- los bloques de diagnostico reportan duplicados activos.
--
-- 1. Contadores activos duplicados por establecimiento/tipo:
--    Cerrar todos menos el de menor id.
--
-- UPDATE contadores c
-- JOIN (
--   SELECT establecimiento, tipoContador, MIN(id) AS keep_id
--   FROM contadores
--   WHERE estado = 1
--   GROUP BY establecimiento, tipoContador
--   HAVING COUNT(*) > 1
-- ) d
--   ON d.establecimiento = c.establecimiento
--  AND d.tipoContador = c.tipoContador
-- SET c.estado = 2
-- WHERE c.estado = 1
--   AND c.id <> d.keep_id;
--
-- 2. Cierres parciales activos duplicados por usuario:
--    Cerrar todos menos el de menor id.
--
-- UPDATE corte_de_caja_parcial p
-- JOIN (
--   SELECT usuario_apertura, MIN(id) AS keep_id
--   FROM corte_de_caja_parcial
--   WHERE COALESCE(fecha_cierre, 0) = 0
--   GROUP BY usuario_apertura
--   HAVING COUNT(*) > 1
-- ) d
--   ON d.usuario_apertura = p.usuario_apertura
-- SET p.fecha_cierre = NOW()
-- WHERE COALESCE(p.fecha_cierre, 0) = 0
--   AND p.id <> d.keep_id;
--
-- 3. Cierres totales activos duplicados por caja:
--    Cerrar todos menos el de menor id.
--
-- UPDATE corte_de_caja c
-- JOIN (
--   SELECT id_Caja, MIN(id) AS keep_id
--   FROM corte_de_caja
--   WHERE COALESCE(fecha_cierre, 0) = 0
--   GROUP BY id_Caja
--   HAVING COUNT(*) > 1
-- ) d
--   ON d.id_Caja = c.id_Caja
-- SET c.fecha_cierre = NOW()
-- WHERE COALESCE(c.fecha_cierre, 0) = 0
--   AND c.id <> d.keep_id;

