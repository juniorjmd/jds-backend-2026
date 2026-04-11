# SQL Hardening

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
