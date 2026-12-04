# Fase 3.2 — Matriz de requisitos

| ID | Requisito | Estado | Evidencia / acción pendiente |
|---|---|---|---|
| DB-01 | Todas las tablas persistentes InnoDB | CUMPLIDO EN TEST | 122/122; revisar con script read-only |
| DB-02 | Preservar datos y metadatos | CUMPLIDO EN TEST | Conteos exactos, AUTO_INCREMENT y collations |
| DB-03 | Respaldo restaurable | PARCIAL | Hash/manifiesto verificados; falta ensayo de restauración |
| DB-04 | Detectar tablas futuras no-InnoDB | PENDIENTE | Incorporar validación automatizada al pipeline canónico |
| INV-01 | Mantener fórmula y saldo operativo | PRESERVADO | `cant_actual` no se modificó en esta continuación |
| INV-02 | Integridad concurrente global | PENDIENTE | Pruebas independientes para ventas, compras, cierre y traslados |
| COMP-01 | Compras aplicadas una sola vez | BLOQUEADO | Defecto duplicador confirmado; diseño durable aún no implementado |
| COMP-02 | Reversión/reaplicación de compras | BLOQUEADO | Falta derivar semántica histórica de costo y contabilidad |
| COMP-03 | Atomicidad de impuestos y asientos | PENDIENTE | IVA ahora InnoDB; faltan fallos forzados y comprobación integral |
| DOC-01 | Medir búsquedas y listados a escala | PARCIAL | Benchmarks SQL sintéticos; faltan API, memoria, concurrencia y datos multi-sucursal |
| DOC-02 | Índices sustentados en evidencia | PARCIAL | Cinco índices probados sintéticamente; costos y uso de vistas por verificar |
| DOC-03 | Paginación desde servidor | PARCIAL | Compras con `_offset`, orden determinista y lookahead |
| DOC-04 | Listados ligeros y detalle bajo demanda | PENDIENTE | La vista aún genera `objeto` completo por fila |
| DOC-05 | Revisar vistas/legacy/N+1 | PENDIENTE | Inventario completo de consultas y consumidores pendiente |
| AUTH-01 | Filtrar autorización antes de paginar | PARCIAL | Se preserva ruta CRUD autorizada actual; falta prueba por documento/finanzas |
| UI-01 | Angular 16 sin cambios de dependencias | CUMPLIDO | Sin actualizar dependencias/framework |
| UI-02 | Compilación WAMP | PENDIENTE | Ejecutar tras cambio Angular |
| UI-03 | Suite Angular completa | NO CUMPLIDO | 4 fallos y Chrome exit -1; solo spec focalizado PASS |
| TEST-01 | Concurrencia multiconexión | PENDIENTE | No ejecutar hasta estabilizar idempotencia de compras |
| TEST-02 | Rollback integral incluyendo IVA positivo | PENDIENTE | Debe aprovechar que resumen IVA ya es InnoDB |
| TEST-03 | E2E navegador | PENDIENTE | Sin prueba completa desde login hasta listado y detalle |
| SEC-01 | Mantener `jds_carwash` intacta | CUMPLIDO OPERATIVAMENTE | Guardias de identidad; ninguna escritura dirigida a esa base |
| SEC-02 | Sin secretos ni despliegues/commits/push | CUMPLIDO | No se añadieron credenciales; no hubo despliegue ni commit |

## Criterio de cierre

La fase no se considera terminada mientras `COMP-01/02`, `COMP-03`,
`INV-02`, `DOC-04/05`, `UI-02/03`, `TEST-01/02/03` y la restauración de
respaldo permanezcan pendientes o bloqueados.
