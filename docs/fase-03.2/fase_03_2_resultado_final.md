# Fase 3.2 — Resultado de revisión

## Estado final: incompleta; no habilitada para despliegue

### Completado

- Se convirtieron todas las 122 tablas persistentes de
  `jds_carwash_test` a InnoDB.
- Se compararon conteos y metadatos antes/después sin diferencias.
- Se verificaron triggers, columna generada y rollback sintético.
- Se aplicó y verificó el quinto índice candidato de documentos.
- Se añadió paginación opcional compatible a Legacy CRUD y se conectó la
  pantalla de listado de compras.
- La prueba de integración SQL con tabla temporal pasó; el spec Angular
  focalizado pasó 4/4, la suite Angular completa pasó 43/43 y el build
  `npm run build:wamp` terminó con exit code 0.

### Parcial

- Hay benchmarks SQL sintéticos e índices con evidencia; no se midieron
  endpoints, memoria, concurrencia ni cargas multi-sucursal realistas.
- La pantalla de compras limita filas y ordena determinísticamente, pero
  continúa usando una vista JSON amplia cuyo plan aún muestra scan y
  materialización.
- La base aislada no contiene suficientes documentos para validar semántica
  y planes reales a escala.

### Bloqueado o pendiente

- Idempotencia durable y edición/reversión de compras: bloqueadas por el
  defecto duplicador reproducido y reglas contables/costos que no deben
  inventarse.
- Rollback completo de impuestos y contabilidad con IVA positivo: pendiente.
- Regresiones completas de ventas, compras, devoluciones, anulaciones y
  traslados: pendientes.
- Pruebas multiconexión de concurrencia: pendientes.
- Optimización de vistas, carga resumida y detalles bajo demanda: pendiente.
- Pruebas E2E completas en navegador contra la API: pendientes; la suite
  Angular de componentes pasó, pero no sustituye E2E.
- Prueba de restauración del dump: pendiente.

## Límites de seguridad y operación

Las escrituras ejecutadas para esta fase se dirigieron al esquema local
`jds_carwash_test` con la cuenta `jds_phase3_test`; no se envió un comando de
escritura a `jds_carwash`. Los scripts guardados comprueban esquema, host,
puerto y usuario. No se modificaron versiones de framework, no hubo
despliegues y no se realizaron commits ni push.

## Próxima aprobación

No se solicita aprobación para reglas ya confirmadas. Antes de continuar con
compras se requiere resolver, con evidencia de los procedimientos instalados,
la reversión exacta de costos, impuestos y movimientos contables para
documentos editados. Hasta entonces, el procedimiento instalado de compras no
debe considerarse seguro para reintentos o edición.
