-- Generador DBA de solo lectura. Revisar y aprobar las sentencias emitidas antes de ejecutarlas.
-- Ejecutar contra el esquema verificado, con el catálogo vigente y la cuenta sombra general.
-- Una concesión por objeto sustituye el alcance observado de esquema de SEG-008.
WITH objetos AS (
    SELECT CONCAT('GRANT SELECT, INSERT, UPDATE, DELETE ON `',
                  REPLACE(TABLE_SCHEMA, '`', '``'), '`.`', REPLACE(TABLE_NAME, '`', '``'),
                  '` TO ', QUOTE({{USUARIO_RUNTIME_GENERAL}}), '@', QUOTE({{HOST_RUNTIME_GENERAL}}), ';') AS sentencia
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE IN ('BASE TABLE', 'VIEW')
      AND TABLE_NAME NOT IN ('documentos_compra_ediciones', 'documentos_compra_aplicaciones', 'session', 'vw_session')
    UNION ALL
    SELECT CONCAT('GRANT SELECT (`key`), UPDATE (estado) ON `', DATABASE(), '`.`session` TO ',
                  QUOTE({{USUARIO_RUNTIME_GENERAL}}), '@', QUOTE({{HOST_RUNTIME_GENERAL}}), ';')
    UNION ALL
    SELECT CONCAT('GRANT SELECT ON `', DATABASE(), '`.`vw_session` TO ',
                  QUOTE({{USUARIO_RUNTIME_GENERAL}}), '@', QUOTE({{HOST_RUNTIME_GENERAL}}), ';')
    UNION ALL
    SELECT CONCAT('GRANT EXECUTE ON ', ROUTINE_TYPE, ' `',
                  REPLACE(ROUTINE_SCHEMA, '`', '``'), '`.`', REPLACE(ROUTINE_NAME, '`', '``'),
                  '` TO ', QUOTE({{USUARIO_RUNTIME_GENERAL}}), '@', QUOTE({{HOST_RUNTIME_GENERAL}}), ';')
    FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE()
      AND ROUTINE_NAME NOT IN ('sp_registrar_compra_bloqueada', 'sp_aplicar_compra_idempotente',
                               'sp_generar_movimientos_cuenta_inventario_compra', 'reconstruir_cuotas_compra_credito')
)
SELECT sentencia FROM objetos ORDER BY sentencia;
