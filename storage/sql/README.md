# SQL Hardening

La documentación, los resultados y el catálogo de scripts se centralizan en
[`jds-docs-2026`](https://github.com/juniorjmd/jds-docs-2026). Este directorio
conserva únicamente scripts ejecutables y referencias SQL históricas
explícitamente marcadas; verifique su estado antes de ejecutar.

Archivo principal:

- `2026-04-10_hardening_documentos_trigger.sql`

Que hace:

- diagnostica duplicados que pueden romper `documentos_BEFORE_UPDATE`
- recrea funciones con `MIN(id)` para evitar errores de cardinalidad
- deja consultas guiadas para limpiar duplicados activos en `contadores`, `corte_de_caja` y `corte_de_caja_parcial`

Cuando usarlo:

- despues de restaurar una base
- antes de probar cancelacion/cierre/cambio de tipo de documento
- cuando aparezca `SQLSTATE[21000]: Cardinality violation: 1242 Subquery returns more than 1 row`

Importante:

- el script endurece funciones, pero no reescribe el trigger
- si los reportes de diagnostico siguen devolviendo filas, el trigger puede continuar siendo fragil por los `SELECT ... INTO` sobre datos duplicados
- en ese caso, aplica la limpieza guiada o refactoriza el trigger para seleccionar por `MIN(id)`/`LIMIT 1`

## Restauración de vistas de JDS Car Wash

`2026-12-03_restaurar_vistas_jds_carwash.sql` contiene las definiciones finales recuperadas del respaldo de abril de 2026. Aplícalo en `jds_carwash` después de importar sus tablas y rutinas si la restauración dejó vistas que solo devuelven constantes. El archivo también crea `vw_act_det_categoria` cuando falta.

`2026-12-03_restaurar_vw_sucursales.sql` restaura por separado la vista que usa la carga inicial de Angular.

## Fase 3.3 - idempotencia de compras

- `2026-12-04_compra_idempotencia_migracion.sql`: crea la estructura persistente
  y el procedimiento reclamo de aplicaciones. Tiene preflight crítico y solo
  permite `jds_carwash_test` en `127.0.0.1:3307`.
- `2026-12-04_compra_trigger_idempotente.sql`: reemplaza
  `documentos_AFTER_UPDATE` con una versión que delega compras al procedimiento
  idempotente y bloquea ediciones de compras ya aplicadas cuando la reversión
  no está disponible.

Estos scripts no se han ejecutado. El bloque C de reversión/reaplicación
permanece limitado hasta contar con una política contable aprobada.

## Fase 3.3.1 - ejecutor controlado

- `2026-12-04_compra_ejecutor.php` valida el entorno, identidad, tablas,
  motores, privilegios y estado previo antes de enviar los scripts SQL.
- Ejecuta la migración y el trigger únicamente sobre
  `jds_carwash_test:3307` con `jds_phase3_test@127.0.0.1`.
- No modifica `jds_carwash`.
- El procedimiento instalado no devuelve result sets desde el trigger y utiliza
  parámetros OUT.
