# Fase 3.2 — Migración integral a InnoDB

## Resultado

La migración candidata se ejecutó únicamente en `jds_carwash_test`
(MariaDB 11.5.2, `sofdla:3307`, usuario limitado al esquema de pruebas).
Resultado posterior: **122/122 tablas persistentes InnoDB; cero tablas
persistentes en otros motores**.

| Estado original | Tablas |
|---|---|
| InnoDB | 117 |
| MyISAM | 5 |

Tablas convertidas:

- `flags`
- `mst_per_clientes_tipos_id`
- `pedidos_proceso`
- `resumen_iva_en_compra_y_venta`
- `sync_historico`

No se cambió `@@default_storage_engine` (permanece MyISAM). Los scripts
persistentes de Fase 3.2 declaran InnoDB explícitamente cuando crean tablas.

## Integridad pre/post

- Conteo exacto de filas comparado en las 122 tablas: cero diferencias.
- La línea base tenía una fila preexistente en `inv_stock_init_lock` y cero
  filas en las otras 121 tablas; ese registro se conservó.
- `AUTO_INCREMENT` y collations comparados: cero diferencias.
- Trigger `flags_BEFORE_UPDATE` y columna generada de IVA fueron probados en
  transacción; comportamiento conservado y datos sintéticos revertidos.
- Migración abortada en un primer intento por su propia referencia textual
  `jds_carwash.%`; se ajustó la guardia para excluir la rutina auxiliar. El
  intento final convirtió las cinco tablas y validó que no quedaran motores
  ajenos a InnoDB.

## Respaldo y recuperación

El dump previo está en el estado privado de sesión como
`jds_carwash_test_pre_phase32_20261204.sql`; tamaño 1.038.131 bytes, SHA-256
`231D9EAE58015F8F6CCC46B834057D9BF5D02DDF2009155B3FFF7F6D1815E7AE`.
Se verificaron el tamaño, el hash y el manifiesto de objetos. **No se probó
una restauración real**, por lo que no se declara restaurable probado.

`ALTER TABLE` genera commits implícitos. Si DDL se interrumpe parcialmente,
el procedimiento de migración se reejecuta para convertir las tablas restantes,
pero la recuperación ante pérdida/corrupción requiere restaurar el respaldo
aislado; no se afirma rollback transaccional de DDL.

## Verificación reproducible

Ejecutar el script read-only
[`2026-12-04_validacion_integral_innodb.sql`](../../../jds-backend-app-2026/storage/sql/2026-12-04_validacion_integral_innodb.sql)
conectado a `jds_carwash_test`. La identidad esperada es `sofdla:3307` y
`jds_phase3_test@127.0.0.1`. El script consulta motores, motor por defecto e
índices de documentos sin modificar datos.

El script de migración
[`2026-12-04_migracion_integral_innodb.sql`](../../../jds-backend-app-2026/storage/sql/2026-12-04_migracion_integral_innodb.sql)
es evidencia del procedimiento guardado, no una instrucción para ejecutar
contra empresas reales.
