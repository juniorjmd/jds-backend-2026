# Fase 3.2 — Matriz de pruebas

| Área | Prueba | Resultado | Evidencia / brecha |
|---|---|---|---|
| InnoDB | Conversión de las cinco tablas | PASS | 122/122 tablas InnoDB |
| Datos | Comparación de conteos exactos | PASS | Cero diferencias; lock preexistente conservado |
| Esquema | AUTO_INCREMENT y collations | PASS | Cero diferencias registradas |
| Compatibilidad | Trigger `flags` y cálculo generado IVA | PASS | Ensayo sintético y rollback |
| Motor | A/B MyISAM frente a InnoDB | NO EJECUTADO | No existe dataset equivalente restaurado ni restauración probada |
| Índices | Índices de documentos | PASS | Cinco definiciones verificadas en la tabla de prueba |
| Búsqueda por fecha | 1 millón de filas sintéticas, 30 muestras | PASS SINTÉTICO | P50/P95: 402,78/464,33 ms sin índice y 0,25/0,46 ms con `(fecha, orden)` |
| Líneas de documentos | 3 millones de filas sintéticas | PASS SINTÉTICO | P50/P95 reportado: 698,11/772,76 ms sin índice; 0,14/0,82 ms con `(orden)` |
| Inserción | Cinco lotes sintéticos | MEDIDO | Costos mayores con índices; no equivale a carga real |
| PHP | CRUD `LIMIT/OFFSET` con tabla temporal | PASS | Página 1, página desplazada, legacy sin offset y validación de parámetros |
| Angular | `documento.service.spec.ts` focalizado | PASS | 4/4, exit code 0 |
| Angular | Suite completa | PASS | 43/43, exit code 0; Chrome Headless |
| PHP/Angular WAMP | Build WAMP después del cambio de página | PASS | `npm run build:wamp`, exit code 0 |
| Compras | Repetición del SP instalado | DEFECTO CONFIRMADO | Duplicó stock, costo y asientos en caracterización de Fase 3.1 |
| Compras | Idempotencia y edición/reversión | PENDIENTE | No hay marcador durable ni reversión contable/costos aprobada |
| Ventas/devoluciones | Integración y rollback tributario | PENDIENTE | Sin regresión completa en Fase 3.2 |
| Concurrencia | Venta/compra/traslado/cierre con sesiones independientes | PENDIENTE | No se completaron las combinaciones requeridas |
| Paginación | Consulta real de vista de compras | PARCIAL | UI paginada; `EXPLAIN` de vista aún muestra scan/temporary/filesort |
| Seguridad | Endpoint y autorización financiera durante paginación | PENDIENTE | Se requiere suite de seguridad completa |
| Browser E2E | Flujos completos en Angular + API | PENDIENTE | No se ejecutó flujo en navegador |
| Rollback | Migración DDL parcial restaurada | PENDIENTE | Dump verificado por hash, restauración real no probada |

## Ajustes y validación Angular

La suite global pasó después de completar la configuración de los specs:
`RouterTestingModule` para los componentes que renderizan `router-outlet`,
dependencias aisladas para el spec de anulación y expectativas vehiculares
alineadas con los nombres de tabla definidos por la aplicación. La ejecución
final utilizó `ng test --watch=false --browsers=ChromeHeadless --no-progress`
y terminó con exit code 0 (43/43).
