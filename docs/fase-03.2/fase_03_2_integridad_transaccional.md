# Fase 3.2 — Integridad transaccional y optimización

## Alcance y estado

La fase continúa en `jds_carwash_test`, MariaDB 11.5.2 en `sofdla:3307`.
La migración integral a InnoDB ya se aplicó en esa base aislada. El índice
candidato por fecha pendiente también se aplicó y verificó. No se modificó
`jds_carwash`, no hubo despliegues ni commits.

Este documento distingue lo probado de lo pendiente. La fase **no está
completa**: idempotencia y reversión de compras, atomicidad tributaria y
contable, regresiones funcionales, concurrencia de operaciones y optimización
de vistas/endpoints aún requieren trabajo.

## Decisiones conservadas

- Angular 16, PHP y MariaDB existentes; sin cambios de framework o versiones.
- `cant_actual` sigue siendo el saldo operativo y se conserva la fórmula de
  conciliación aprobada.
- Servicios no descuentan existencias físicas. Las existencias negativas
  históricas no se corrigen automáticamente.
- El tránsito se conserva en los detalles de traslados `EN_TRANSITO`, no en
  bodegas virtuales.
- `idBodegaVitual` y `NameBodegaVirtual` permanecen por compatibilidad
  histórica con Odoo; `idBodegaStock` es la ubicación operativa.
- El backend mantiene el control de la conexión empresarial; Angular no puede
  seleccionar una base de datos.

## Implementado y probado en esta continuación

- Índice `ix_documentos_fecha_orden(fecha, orden)` creado solamente en
  `jds_carwash_test`. Los otros cuatro índices candidatos ya compatibles se
  omitieron por el script reejecutable. La definición quedó verificada en
  `information_schema.STATISTICS`.
- CRUD genérico: soporte opcional de `_offset`, validado como entero no
  negativo y permitido solo junto con `_limit`. Sin `_offset`, las llamadas
  existentes conservan el comportamiento anterior.
- Listado de compras: orden determinista por `orden DESC`, 25 registros
  visibles, lookahead de un registro para habilitar “Siguiente”, y navegación
  anterior/siguiente.
- Prueba PHP con tabla temporal: página inicial y página desplazada correctas,
  selección legacy sin paginación sin cambios, y rechazo de desplazamiento sin
  límite.
- Prueba del servicio Angular de documentos: 4/4 casos PASS con Chrome
  Headless.

## Hallazgos y bloqueos

1. **Compras — bloqueante:** la caracterización de Fase 3.1 reprodujo
   aplicación duplicada de cantidades, costo y asientos al repetir el
   procedimiento instalado. No existe aún marcador durable ni reversión segura
   validada; no se reemplazó el procedimiento.
2. **Vista de compras — cuello de botella:** `vw_obj_documentos_compra`
   incorpora agregaciones JSON, líneas, pagos y otras vistas. El `EXPLAIN`
   aislado mostró scan de `documentos`, tabla temporal/filesort y joins a
   vistas derivadas. Añadir límite a la respuesta reduce el volumen transferido,
   pero no demuestra que la vista deje de procesar todas las filas.
3. **Pruebas del sistema:** no se completaron regresiones completas de
   compras, ventas, impuestos, contabilidad ni pruebas de concurrencia reales
   de los escritores de inventario.
4. **Angular global:** el intento de suite ejecutó 43 pruebas, con 39
   correctas y 4 fallidas; Chrome se desconectó y el proceso terminó con
   código `-1`. Las fallas observadas incluyen tres componentes de pruebas de
   creación y una expectativa de `VehiculosService`; no se atribuyen a la
   paginación. El test de documento focalizado sí pasó.
5. **Base aislada:** el respaldo previo está verificado por tamaño/hash y
   manifiesto de objetos, pero no se ensayó una restauración real.

## Próximos bloques

1. Resolver compras con definición validada de revisión, marcador, reversión,
   costo y asientos; no inventar semántica contable.
2. Sustituir la carga de objetos JSON completos en listados por resumen
   paginado y detalle bajo demanda, conservando el contrato de impresión y
   detalle.
3. Medir endpoint/API y planes de consulta con datos realistas multi-sucursal,
   además de las tablas temporales sintéticas.
4. Completar rollback tributario/contable, concurrencia multiconexión,
   regresiones de ventas/devoluciones/traslados y E2E.
5. Inventariar escritores legacy; cualquier escritor no protegido sigue siendo
   bloqueo de despliegue.

## Artefactos relacionados

- Migración InnoDB: `../../../jds-backend-app-2026/storage/sql/2026-12-04_migracion_integral_innodb.sql`
- Validación read-only: `../../../jds-backend-app-2026/storage/sql/2026-12-04_validacion_integral_innodb.sql`
- Índices: `../../../jds-backend-app-2026/storage/sql/2026-12-04_indices_documentos_candidato.sql`
- Matriz de pruebas: `./fase_03_2_matriz_pruebas.md`
- Resultado: `./fase_03_2_resultado_final.md`
