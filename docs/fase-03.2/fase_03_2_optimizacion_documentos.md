# Fase 3.2 — Optimización de documentos

## Cambios realizados

El CRUD legado acepta `_offset` opcional para `select` y `selectByLoggedUser`.
El valor debe ser entero no negativo y requiere un `_limit` positivo. El
repositorio concatena solo enteros normalizados al `LIMIT ... OFFSET ...`;
sin `_offset`, el SQL anterior permanece igual.

`DocumentoService.getCompras()` solicita 26 filas ordenadas por `orden DESC`.
La pantalla de compras muestra 25 y usa la fila adicional para determinar si
existe una página siguiente. El `orden` único produce orden determinista. No
se añadió conteo total separado; tampoco se cambió el límite de otros
consumidores legacy.

La consulta sigue solicitando `objeto`, que contiene detalles y pagos. Este
cambio limita las filas de respuesta, pero no es aún carga diferida de detalle
ni una sustitución de la vista.

## Hallazgo principal de plan

La vista `vw_obj_documentos_compra` filtra por
`GetIdTipoDocumentoPorNombre('comprobante_compras')` y compone campos de
establecimiento, cliente, contabilidad, pagos, impuestos y detalles JSON.
El `EXPLAIN` realizado con la tabla de pruebas vacía mostró:

- `documentos`: `ALL`, sin índice seleccionado, más `Using temporary` y
  `Using filesort`.
- Joins y subconsultas derivadas para pagos, impuestos y líneas.
- El plan estima una fila por las tablas vacías; no representa cardinalidad
  productiva.

Por ello, la paginación actual reduce JSON y filas entregadas al navegador,
pero no prueba que el costo interno de la vista sea acotado a 26 documentos.
Debe implementarse un listado resumido en SQL y cargar el documento completo
solo al abrir/imprimir, después de preservar el contrato funcional.

## Índices aplicados en `jds_carwash_test`

| Índice | Definición | Uso propuesto |
|---|---|---|
| `ix_documentos_numero` | `documentos(idDocumentoFinal)` | Búsqueda exacta por número |
| `ix_documentos_tipo_fecha_orden` | `documentos(tipoDocumentoFinal, fecha, orden)` | Listados por tipo y fecha |
| `ix_documentos_fecha_orden` | `documentos(fecha, orden)` | Filtro de fecha sin tipo |
| `ix_documentos_cliente_orden` | `documentos(cliente, orden)` | Documentos por cliente |
| `ix_documentos_listado_orden` | `documentos_listado_productos(orden)` | Acceso a líneas por documento |

Los cinco se validaron por nombres y columnas. El índice de fecha se aplicó en
esta continuación; los otros cuatro ya existían y el script los omitió. No se
eliminó ningún índice legado.

## Riesgos y límites

- No se ha medido el tiempo total de endpoint, tamaño JSON del backend,
  memoria PHP ni concurrencia.
- La vista y los procedimientos de lectura restantes aún no se optimizaron.
- Los índices elevan costos de escritura; el benchmark sintético midió
  aproximadamente +88% en P50 de inserción de documentos al añadir tres
  índices candidatos y +16% en detalles al añadir índice por `orden`. Son
  lotes pequeños y no sustituyen pruebas de carga.
- El índice `(fecha, orden)` redujo el tiempo de consulta sintética, pero no
  se ha probado que la vista real lo utilice.
- Las búsquedas con comodín inicial siguen sin una ruta alternativa
  equivalente validada.

La trazabilidad de percentiles y planes se encuentra en
[`fase_03_2_benchmark_documentos.md`](./fase_03_2_benchmark_documentos.md).
