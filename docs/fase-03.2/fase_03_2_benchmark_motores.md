# Fase 3.2 — Benchmark de motores de almacenamiento

## Resultado honesto

La migración de las cinco tablas MyISAM a InnoDB se verificó por estructura y
conteo de filas, pero **no se completó una comparación A/B de rendimiento
MyISAM frente a InnoDB con datos equivalentes**.

Los benchmarks de consultas y escrituras de documentos usaron
`documentos` y `documentos_listado_productos`, que ya eran InnoDB antes de la
migración. Sus resultados miden efectos de índices en tablas temporales, no el
impacto de cambiar el motor.

## Evidencia del cambio de motor

- Antes: 122 tablas persistentes, 117 InnoDB y cinco MyISAM.
- Después: 122 tablas persistentes InnoDB.
- Conteos exactos de las 122 tablas: cero diferencias; se conservó una fila
  previa de `inv_stock_init_lock` y las otras tablas estaban vacías.
- `AUTO_INCREMENT`, collations, trigger de `flags` y cálculo generado de IVA
  se comprobaron tras la conversión.
- No se cambió el valor global `default_storage_engine`.

## Requisitos para completar A/B

1. Restaurar el dump verificado a una segunda base desechable y probar la
   restauración; no utilizar `jds_carwash`.
2. Ejecutar el mismo dataset y consultas sobre el snapshot original y el
   snapshot InnoDB, controlando versión, índices, estadísticas y caché.
3. Medir P50/P95/P99 con suficientes muestras, CPU, I/O, memoria, índices,
   costo de escritura y carga concurrente.
4. Aislar el efecto del motor del efecto de los índices y cambios de consulta.

El equipo observado fue Windows/WAMP, Intel Core i5-12450H (8 núcleos/12
hilos), 23,7 GiB de RAM total; durante las comprobaciones había
aproximadamente 5,5 GiB libres. Docker no estaba disponible. Estas medidas no
son estimaciones de una instalación empresarial.
