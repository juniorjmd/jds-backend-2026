# Fase 3.2 — Benchmark sintético de documentos

## Método

Benchmarks ejecutados en MariaDB 11.5.2 local sobre tablas temporales creadas
con la estructura real. Se usaron 10.000, 100.000, 500.000 y 1.000.000
documentos, con tres detalles por documento. Los datos no contienen
información personal y las tablas temporales se eliminaron al cerrar la
conexión. A 1.000.000 de documentos se generaron 3.000.000 de líneas.

Los percentiles de la matriz principal usan 30 muestras por escenario. La
prueba separada del índice de fecha también usa 30 muestras por escenario. Se
midió SQL en caché/caliente; no endpoint PHP, memoria, CPU por petición,
concurrencia o caché fría. El dataset usa una sucursal/establecimiento/caja y
no representa topología empresarial completa.

## Consulta paginada/búsqueda en 1.000.000 de documentos

| Operación | Sin índice candidato P50/P95 | Con índice P50/P95 |
|---|---:|---:|
| Número exacto | 232,40 / 263,06 ms | 0,21 / 0,48 ms |
| Fecha, ventana de dos meses | 402,78 / 464,33 ms | 0,25 / 0,46 ms |
| Cliente | 8,78 / 12,02 ms | 0,27 / 0,56 ms |

La prueba independiente de fecha usó exactamente un índice compuesto
`(fecha, orden)`: `EXPLAIN` cambió de scan completo con filesort a range sobre
`idx_phase32_doc_date` con lectura cubierta. El medidor en esa ejecución dio
P50/P95 de 402,78/464,33 ms sin índice y 0,25/0,46 ms con índice. El índice
real `ix_documentos_fecha_orden` se aplicó después en la tabla de pruebas, que
no contiene el dataset sintético.

## Escala sin índices candidatos

| Filas | Número exacto P50/P95 | Fecha P50/P95 | Líneas por documento P50/P95 |
|---:|---:|---:|---:|
| 10.000 | 1,69 / 2,88 ms | 2,49 / 3,50 ms | 8,61 / 10,06 ms |
| 100.000 | 14,27 / 17,69 ms | 29,72 / 47,08 ms | 94,64 / 111,26 ms |
| 500.000 | 79,11 / 105,60 ms | 140,22 / 173,96 ms | 730,52 / 856,44 ms |
| 1.000.000 | 232,40 / 263,06 ms | 407,52 / 470,31 ms | 1.407,58 / 1.649,73 ms |

Las mediciones de líneas corresponden a agregaciones por `orden`; los
resultados no predicen la latencia de las vistas completas en producción.

## Prueba de tres millones de detalles

La consulta por `orden`, que refleja la agrupación de
`vw_obj_listado_documento_iddoc`, mejoró desde P50/P95 de aproximadamente
698,11/772,76 ms sin índice hasta 0,14/0,82 ms con índice `(orden)`. La lectura
usó tres millones de filas sintéticas.

## Costo de escritura medido

Cinco lotes de 10.000 encabezados y 30.000 detalles:

| Inserción | Sin índice: P50 / máximo | Con índice: P50 / máximo |
|---|---:|---:|
| Documentos (tres índices candidatos) | 52,834 / 67,089 ms | 99,507 / 178,052 ms |
| Detalles (índice por `orden`) | 155,039 / 164,775 ms | 180,279 / 206,265 ms |

El número de muestras de escritura es cinco; se muestra la mediana y el
máximo, no se presenta el máximo como P95. El impacto es una aproximación de
tablas temporales locales.

## Interpretación

- Los índices mejoran las búsquedas sintéticas que coinciden con sus claves.
- Las mejoras no demuestran latencia de endpoint ni comportamiento de vistas
  complejas.
- Las vistas pueden impedir predicate pushdown; se observó scan de
  `documentos` en `vw_obj_documentos_compra` incluso después de aplicar
  índices.
- El costo de escritura debe medirse sobre flujos reales antes de aprobar
  despliegue empresarial.
- Los resultados de `documentos` y detalles no prueban una mejora causada por
  el cambio de motor: esas tablas ya eran InnoDB antes de esta migración.

Los datos crudos de esta sesión se guardaron fuera del repositorio en el
estado de sesión; no son archivos de aplicación ni contienen credenciales.
