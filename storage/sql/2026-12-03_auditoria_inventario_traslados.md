# Auditoría técnica: traslados de inventario

**Fecha:** 2026-12-03  
**Alcance:** migración SQL y backend PHP de traslados. No se revisó ni modificó Angular.  
**Ejecución en base de datos:** ninguna.  
**Veredicto:** **no aplicar la migración original en producción** hasta resolver permisos por bodega, validar la base real y completar las verificaciones previas.

> **Actualización:** las observaciones iniciales siguientes describen el primer análisis. La sección [Estado actualizado del trabajo](#estado-actualizado-del-trabajo) registra las correcciones PHP realizadas posteriormente y reemplaza los hallazgos que allí se marcaron como resueltos.

## Alcance y evidencia

Se revisaron la migración propuesta, el servicio, repositorio, controlador y mapeo de acciones PHP, además de los volcados SQL disponibles. El volcado backend más reciente encontrado está fechado 2026-04-10; es evidencia histórica, no prueba del esquema instalado actualmente.

La comprobación offline de `inv_mst_producto_existencias` en ese volcado encontró **3.998 filas y 0 pares duplicados** por `(id_producto, id_bodega)`. Esta comprobación no sustituye el diagnóstico sobre la base destino, que puede haber cambiado desde el volcado.

Archivos principales revisados:

- `app/Modules/Inventario/Services/InventarioService.php`
- `app/Modules/Inventario/Repositories/InventarioRepository.php`
- `app/Modules/Inventario/InventarioController.php`
- `config/inventario-actions.php`
- `storage/sql/2026-12-03_inventario_traslados.sql`
- Volcado `miscelaneo/exportes/backend/dumps/jds_carwash_20260410_202826.sql`
- Definición histórica `sp_cerrar_inventario` y `sp_trasladar_Producto` en `miscelaneo/legacy/jds-backend-legacy/base_de_datos/procedimientos_jds_car_wash_20240625.sql`

## Hallazgos

| Prioridad | Hallazgo | Evidencia y efecto |
|---|---|---|
| **Bloqueante** | No existe autorización por bodega en los métodos auditados. | El servicio solo resuelve autenticación y comprueba que las bodegas estén activas. No comprueba que el usuario tenga permiso sobre origen o destino. Las consultas de historial/detalle tampoco aplican ámbito por usuario/bodega. Un usuario autenticado podría intentar operar o consultar traslados fuera de su ámbito. No desplegar los endpoints hasta definir e implementar esta política. |
| **Alta** | La creación idempotente puede devolver un traslado perteneciente a otra persona si se conoce/reutiliza el `request_id`. | La búsqueda es global por `request_id`; la comparación de contenido no incluye `usuario_creacion` ni permiso del usuario actual. El UUID único no debe actuar como control de acceso. |
| **Alta** | La migración no restringe estados ni impide cantidades no positivas a nivel de base de datos. | `estado` es `VARCHAR(20)` y `cantidad` es `DECIMAL(10,2)` sin `CHECK`. El servicio valida cantidades finitas, positivas y con máximo dos decimales; los estados se gobiernan en PHP, pero una escritura directa puede introducir valores inválidos. |
| **Alta** | La operación de despacho/recepción depende de que el registro encabezado y las existencias usen InnoDB. | La migración declara InnoDB para sus tablas nuevas. El volcado indica InnoDB para `inv_bodegas`, `inv_mst_producto` y `inv_mst_producto_existencias`; debe confirmarse en destino antes de depender de `FOR UPDATE` y rollback. |
| **Alta** | El índice único de existencias es requisito funcional y tiene riesgo de fallo por datos existentes. | `ensureProductExistence()` depende de la clave única `(id_producto, id_bodega)` para que `ON DUPLICATE KEY UPDATE` evite filas repetidas. El despacho y recepción también actualizan por producto+bodega; con duplicados, una actualización puede afectar varias filas. La migración original abortará al crear el índice si existen duplicados. |
| **Alta** | La migración original no es reejecutable ni atómica. | `ALTER TABLE` y cada `CREATE TABLE` realizan commits implícitos en MySQL/MariaDB. Si una sentencia falla, pueden quedar el índice o algunas tablas creadas; volver a ejecutar todo falla por objetos existentes. |
| **Media** | La comprobación de bodegas distintas ocurre al crear el borrador, pero no se repite al despachar/recibir y no hay restricción en la tabla. | El flujo normal no permite origen=destino; datos insertados o alterados fuera del servicio podrían evadirlo. Añadir comprobación defensiva en transiciones y un `CHECK` en una versión compatible. |
| **Media** | Se bloquean encabezado y stock, pero el orden de bloqueo de bodegas puede causar deadlocks en operaciones opuestas. | Despacho y recepción hacen `SELECT ... FOR UPDATE` al encabezado antes de comprobar el estado, como requiere la idempotencia. Luego bloquean origen y destino en el orden recibido; traslados A→B y B→A pueden bloquear las bodegas en orden inverso. InnoDB puede abortar una transacción; no se pierde atomicidad, pero la operación puede fallar. Bloquear bodegas ordenadas por ID y tratar deadlocks con reintento limitado y seguro. |
| **Media** | El registro de movimientos se apoya en campos acumulados y el ledger propio del traslado. | El despacho/recepción actualizan `trasladoOut`, `trasladoIn`, `ult_mov` y la existencia dentro de la transacción. `inv_traslado_bodegas_detalle` y el historial identifican producto/cantidad y estados, pero no hay una tabla genérica de movimientos con una fila enlazada al ID del traslado por cada asiento. En el volcado revisado, `inv_inventario_ingreso_aplicado` registra ajustes físicos, no un traslado en dos fases; no conviene reutilizarlo con semántica distinta ni crear una segunda tabla genérica de kardex sin inventariar primero la arquitectura instalada. |
| **Alta** | `sp_cerrar_inventario` no muestra una transacción explícita y usa patrón contar→actualizar/insertar. | En la definición histórica revisada no aparecen `START TRANSACTION`, `COMMIT`, `ROLLBACK` ni handler de excepción para este procedimiento. Escribe encabezado, existencias, aplicado y elimina auxiliar; puede dejar cambios parciales. También hace `COUNT(*)` seguido de `INSERT` sin bloqueo, lo que puede competir con el nuevo índice único y con traslados. Requiere auditoría/corrección independiente antes de depender de él junto con el índice. |
| **Alta** | Existe un procedimiento histórico `sp_trasladar_Producto` sin el ciclo transaccional propuesto. | La definición histórica valida existencia y stock con lecturas sin `FOR UPDATE`, no comprueba bodega distinta ni cantidad positiva y no inicia transacción. El servicio PHP actual deshabilita la acción heredada, pero una instalación podría conservar el procedimiento y otros clientes podrían llamarlo directamente. Confirmar si está instalado y restringir/retirar su ejecución mediante el proceso autorizado. |
| **Pendiente** | No se pudo confirmar una relación bodega–sucursal/empresa ni el motor/versionado real. | `inv_bodegas` del volcado no presenta `id_sucursal`/`id_empresa`; tampoco hay claves foráneas visibles que relacionen la bodega con sucursal. La versión instalada debe consultarse en destino. |

## Validación de los 14 puntos solicitados

1. **Tipos de FK:** en el volcado, `inv_bodegas.id` es `BIGINT` con signo, `inv_mst_producto.id` es `VARCHAR(10) latin1_swedish_ci`; las columnas de la migración coinciden en los ejemplos revisados. `id_traslado` y `id` también son `BIGINT` con signo. Verificar los metadatos de destino con el script previo; no basarse solo en el volcado. `inv_mst_producto_existencias.id_producto` es `VARCHAR(255)`, pero la migración no crea FK desde stock.
2. **Duplicados:** el volcado analizado no presenta duplicados en los 3.998 registros incluidos; el resultado actual de producción sigue pendiente. El preflight lista duplicados y no debe continuarse si devuelve filas.
3. **InnoDB:** las tres tablas base indicadas y las tablas nuevas usan InnoDB en el volcado/migración. El motor real debe confirmarse en destino.
4. **Cantidad > 0:** validada en PHP mediante `isValidTransferQuantity`; falta una restricción de base de datos en la migración original.
5. **Bodegas distintas:** validado al crear borrador; falta CHECK en DDL y guardia defensiva en despacho/recepción.
6. **Estados permitidos:** las transiciones PHP aceptan `BORRADOR`, `EN_TRANSITO`, `RECIBIDO` y `CANCELADO`; el esquema original no limita el valor almacenado.
7. **Idempotencia:** creación usa UUID único y comparación de contenido; despacho y recepción bloquean el encabezado con `FOR UPDATE` antes de validar el estado y devuelven el resultado existente si ya avanzó. La idempotencia de creación debe además exigir el mismo usuario autorizado.
8. **Concurrencia:** `getTransfer(..., true)` y `lockProductExistence()` bloquean registros; los updates tienen condición de stock suficiente. El bloqueo serializa el mismo traslado y reduce carreras, pero el orden inverso de lock de bodegas puede producir deadlocks. No se hizo prueba concurrente en base real.
9. **Movimientos/trazabilidad:** se actualizan existencias y contadores de traslado; detalles e historial se registran dentro de la transacción. No hay un asiento genérico por cada movimiento con referencia directa de transferencia en el volcado inspeccionado.
10. **Bodega/sucursal:** no se encontró relación en el esquema de bodegas del volcado. No es posible garantizar que origen y destino pertenezcan a la misma sucursal/empresa.
11. **Ejecución parcial:** la migración original no soporta rollback transaccional ni reejecución segura. Aplicar por etapas, capturar estado previo y reconciliar cada objeto después de error.
12. **MySQL/MariaDB:** versión destino desconocida. El volcado contiene `utf8mb4_0900_ai_ci` en contexto de rutinas, compatible con MySQL 8 y no universal en MariaDB; no prueba por sí solo la versión del servidor actual. La migración candidata usa `CHECK`; exige MySQL ≥ 8.0.16 o MariaDB ≥ 10.2.1 para que se aplique. Confirmar antes.
13. **`sp_cerrar_inventario`:** procedimiento histórico sin transacción explícita; puede hacer aplicación parcial y competir por pares producto+bodega.
14. **Permisos:** no se encontró control PHP de acceso del usuario a bodegas. La verificación de autenticación no reemplaza autorización de recurso.

## Despacho/recepción: respuesta específica

- **Sí:** ambos métodos abren transacción, bloquean primero el encabezado con `SELECT ... FOR UPDATE` y luego comprueban su estado. Las transiciones repetidas se tratan como idempotentes (`EN_TRANSITO` para despacho y `RECIBIDO` para recepción).
- **Sí:** actualizaciones de stock, cambio de estado y escritura del historial ocurren antes del mismo `commitInternal()`. En caso de excepción, ejecutan `rollBackInternal()`. `BaseRepository` usa el mismo objeto PDO para transacción y operaciones.
- **Condiciones:** esta garantía solo se sostiene si todas las tablas involucradas son InnoDB y la conexión no cambia durante la operación. El índice único producto+bodega también debe estar activo para la creación concurrente de existencias destino.

## Correcciones propuestas

1. Sustituir la migración original por la candidata `2026-12-03_inventario_traslados_v2.sql`, tras ejecutar y revisar el preflight y confirmar versión.
2. En PHP, añadir autorización explícita por bodega para crear, editar, despachar, recibir, cancelar, listar y consultar detalle. Comprobar propiedad/permisos al reintentar un `request_id`.
3. Revalidar `origen != destino` al despachar y recibir; mantener la validación de cantidad en backend y reforzarla en DDL.
4. Bloquear filas de bodega en orden determinista (`min(id)`, luego `max(id)`) para reducir deadlocks. Mantener el rollback y reportar/reintentar deadlocks con límite.
5. Revisar `sp_cerrar_inventario` y cualquier `sp_trasladar_Producto` instalado. Antes de crear el índice único, definir cómo corregir duplicados y garantizar que los procesos legacy respeten esa unicidad y la transacción.
6. No reutilizar `inv_inventario_ingreso_aplicado` como registro de traslado. Mantener el encabezado/detalle/historial del traslado como evidencia del ciclo, o definir una integración explícita con un ledger general si la arquitectura instalada ya dispone de él.
7. Confirmar un modelo de sucursal/empresa y aplicar la misma regla en backend antes de permitir traslados entre ámbitos.

## Aplicación y recuperación segura

No ejecutar mientras el preflight tenga duplicados, huérfanos, motores incompatibles, objetos homónimos con estructura distinta, o permisos/versiones sin confirmar.

1. Obtener backup verificable y registrar `SHOW CREATE TABLE` de las tablas base, índices existentes, versión/edición, rutinas y triggers. Hacer prueba de restauración del backup.
2. Detener temporalmente escrituras de inventario (incluidos cierre de inventario, ventas y procedimientos legacy) durante la corrección del par único y aplicación del DDL.
3. Ejecutar el script previo en la base destino y guardar su salida. Resolver duplicados **con regla de negocio y conciliación**, no borrar ni fusionar automáticamente.
4. Aplicar la migración por sentencia en ventana aprobada. DDL hace commits implícitos: después de un error, comparar cada índice/tabla/constraint en `information_schema` y continuar desde el último objeto validado; no repetir el archivo completo a ciegas.
5. Habilitar endpoints solo cuando todas las tablas, restricciones e índices estén completos, y probar despacho/recepción/rollback en staging con concurrencia y contra `sp_cerrar_inventario`.
6. **Reversión:** primero deshabilitar rutas y detener escrituras. No borrar tablas de traslados si contienen operaciones; son evidencia contable y operativa. Restaurar desde backup si hubo corrupción. Solo en una instalación de prueba o si se demuestra que las tres tablas están vacías, retirar las FK y tablas nuevas en orden historial→detalle→encabezado; retirar el índice único solo si se confirma que el esquema anterior lo requería ausente y que los procesos en producción no dependen de él. No hay rollback DDL automático seguro para datos de traslados ya creados.

## Artefactos preparados

- Candidata corregida, no ejecutada: `2026-12-03_inventario_traslados_v2.sql`
- Diagnóstico previo, solo lectura: `2026-12-03_validar_inventario_traslados.sql`
- Este informe incluye el procedimiento de recuperación/reversión; no se generó un script `DROP` automático que pudiera eliminar evidencia.

## Estado actualizado del trabajo

### Seguridad, autorización e idempotencia

- La aplicación usa una base configurada por instancia (`DB_DATABASE`); no se encontró resolución dinámica de empresa desde la sesión. Esto **no demuestra** si producción tiene una base por empresa o una base compartida.
- El ámbito existente disponible para el backend es `rel_usuario_cajas` → `vw_cajas`, con las bodegas de stock/virtuales y el `establecimiento` asociado a la caja. Las bodegas no representan directamente establecimientos ni tienen una columna de empresa/sucursal en el esquema histórico analizado.
- No se añadieron tablas de permisos. Los traslados usan la relación existente; se exige acceso a ambas bodegas y un establecimiento común. El ámbito se obtiene del usuario autenticado en backend, no de un ID de usuario enviado por Angular. Usuarios sin asignaciones quedan denegados.
- Crear, editar, despachar, recibir, cancelar, listar y ver detalle validan el ámbito antes de operar o revelar el traslado. La recuperación `request_id` comprueba acceso antes de devolver datos y rechaza el token si se reutiliza con contenido incompatible. Las transiciones continúan bloqueando el encabezado antes de comprobar estado.
- El detalle de producto filtra existencias por bodegas del usuario; la consulta de existencia asociada a un documento valida su bodega. Las lecturas que no pueden asociar el saldo con una bodega autorizada no revelan esa cantidad.
- Devoluciones/cancelaciones/conversión de cotización validan acceso a las bodegas de las líneas, bloquean las líneas y las bodegas en orden ascendente, verifican cantidad disponible antes de devolver y permanecen en la transacción PHP. La cancelación/conversión comprueba además pertenencia del documento antes de restaurar stock. No se ha certificado que las tablas de destino sean InnoDB en el servidor desplegado.
- El endpoint genérico de procedimientos deniega los procedimientos legacy identificados que modifican existencias (`sp_trasladar_Producto`, procedimientos `sp_devolver_producto*` y `sp_facturar_orden_compra`). `sp_cerrar_inventario` conserva un flujo específico que reemplaza el usuario por la identidad de sesión, exige acceso a la bodega y ejecuta con bloqueo/transacción externa.
- **Bloqueo de compatibilidad:** la denegación genérica de `sp_facturar_orden_compra` puede afectar la facturación legacy de compras. No existe aún un flujo PHP dedicado que permita conservarla y comprobar el ámbito; confirmar con el propietario antes del despliegue. Los procedimientos de devolución siguen disponibles solo a través de los flujos PHP autorizados.

### Procedimientos legacy: referencias, transacciones y riesgos

| Procedimiento | Referencias actuales | Evidencia histórica y estado |
|---|---|---|
| `sp_cerrar_inventario` | `LegacyCrudService::procedure()` → `LegacyCrudRepository::executeInventoryCloseProcedure()`; el cierre del módulo de inventario usa este dispatch. | El volcado histórico no contiene transacción propia ni handler de rollback. PHP valida el usuario y la bodega y abre transacción solo cuando no hay una ya activa; bloquea la bodega y deja el commit/rollback al dueño externo. Se preparó un candidato versionado que no reemplaza el procedimiento existente. |
| `sp_trasladar_Producto` | Repositorio y acción legacy aún existen como referencia; el flujo de aplicación lo rechaza/deshabilita y el dispatch genérico lo bloquea. | El volcado histórico lee saldos sin `FOR UPDATE`, no comprueba saldo mediante update condicional y no inicia transacción. No sustituir el ciclo de dos fases ni retirar permisos de base sin confirmar clientes externos. |
| `sp_devolver_producto`, `sp_devolver_producto_cotizacion` | `DocumentosRepository`; también `InventarioRepository` para la devolución legacy protegida. | Las definiciones históricas actualizan la existencia con `cant_actual = cant_actual + cantidad`; no abren transacción, no bloquean la línea/existencia ni exigen fila afectada. El handler devuelve un resultado de error como fila de datos, que los servicios deben inspeccionar. Las llamadas actuales PHP usan transacción y lock de bodega. |
| `sp_devolver_producto_devolucion`, `sp_devolver_producto_nota_debito` | `DocumentosRepository`, dentro de creación de devoluciones/notas débito. | Definiciones vistas solo en un respaldo histórico. Cambian línea y existencia, pero no se verificó la instalación actual. Las validaciones PHP ahora limitan la cantidad a la disponible y bloquean la línea/bodega. La rutina de nota débito además tiene efectos contables; no se generó reemplazo SQL sin esquema y definición instalados. |
| `sp_facturar_orden_compra` | Definición histórica `base_de_datos/procedimientos/sp_facturar_orden_compra.sql`; no se halló un wrapper dedicado en la aplicación actual. | Código histórico usa contar→insertar o leer→actualizar para el par producto/bodega y suma compras/cantidad, sin lock visible en el fragmento. Se bloqueó su acceso genérico; un wrapper seguro requiere aprobación y determinar la ruta de compras activa. |

Las versiones SQL y los volcados revisados son evidencia histórica. No se pudo confirmar `SHOW CREATE PROCEDURE`, triggers, permisos `EXECUTE` ni los clientes externos de la base instalada. Ningún procedimiento se reemplazó ni se ejecutó.

### Concurrencia global y movimientos

- **Ventas en el backend nuevo:** transacción PHP, bloqueo de bodega y decremento condicional `cant_actual >= cantidad`; un saldo insuficiente concurrente causa rollback.
- **Traslados nuevos:** se bloquea el encabezado antes de validar estado; se bloquean bodegas en orden determinista y existencias; saldo, estado e historial se confirman juntos. Idempotencia evita repetir despacho/recepción.
- **Devoluciones:** ahora bloquean las líneas y bodegas relacionadas dentro de la transacción; las definiciones históricas de procedimientos por sí solas no bastan para proteger llamadas directas.
- **Cierre de inventario:** el wrapper PHP garantiza transacción externa y lock de bodega cuando no hay transacción activa. El procedimiento histórico actualiza saldos absolutos basados en lecturas previas y no es globalmente seguro frente a escritores que no respetan el lock de bodega.
- **Compras:** la rutina histórica detectada hace count-then-insert y suma el saldo; no se confirmó el procedimiento ni la ruta desplegada. El dispatch genérico queda bloqueado hasta contar con wrapper autorizado.
- **Copia antigua de ventas:** `miscelaneo/legacy/jds-backend-legacy/services/view/action/ventas/index.php` contiene un patrón de lectura y descuento no condicional; no se confirmó si está desplegada y no se modificó.
- **Triggers históricos:** el volcado backend de 2026-04 registra trigger de importación que puede sobrescribir `cant_inicial`/`cant_actual` desde un feed, además de triggers que inicializan pares producto/bodega con inserts sin `ON DUPLICATE KEY`. No se pudo determinar si existen en el servidor destino. Si están activos, requieren revisión antes del índice único y de habilitar el ciclo de traslados.
- Las tablas `inv_mst_producto_existencias`, inventario aplicado, auxiliares, ventas y compras deben ser InnoDB y todos los escritores deben cooperar con el lock de bodega o usar actualizaciones aritméticas/condicionales. La concurrencia real no se probó.

### Migración V2 y recuperación

- La V2 usa `ENUM` para estados y `CHECK` para cantidad positiva, bodegas distintas y descripción no vacía; la aplicación de `CHECK` exige MySQL ≥ 8.0.16 o MariaDB ≥ 10.2.1.
- Se hizo la creación más reanudable: comprueba un índice único equivalente en cualquier orden de columnas antes de añadirlo y usa `CREATE TABLE IF NOT EXISTS`. Esto **no convierte el DDL en atómico** ni certifica que tablas preexistentes sean compatibles; se deben inspeccionar `SHOW CREATE TABLE`/índices antes de reanudar y revisar el resultado final.
- El preflight de solo lectura ahora incluye rutinas de inventario/retorno, motores, duplicados/huérfanos, tipos/FK, triggers, estructuras de movimientos e inventario, y metadatos de `rel_usuario_cajas`, `cajas`, `vw_cajas` y `sucursales`. No consulta valores de configuración o credenciales.
- No se eliminan ni fusionan datos existentes. Ante error parcial: detener escritores, comparar objetos y restricciones con preflight/DDL, respaldar, reanudar solo desde el último objeto validado; no repetir a ciegas ni ejecutar `DROP`. Reversión de tablas de traslado solo se considera si están vacías y con aprobación; si contienen movimientos, conservarlas como evidencia.

### Archivos PHP involucrados

Modificados o directamente implicados en las correcciones:

- `app/Modules/Auth/AuthContext.php`
- `app/Modules/Auth/Repositories/AuthRepository.php`
- `app/Modules/Inventario/Services/InventarioService.php`
- `app/Modules/Inventario/Repositories/InventarioRepository.php`
- `app/Modules/Ventas/Services/VentasService.php`
- `app/Modules/Ventas/Repositories/VentasRepository.php`
- `app/Modules/Documentos/Services/DocumentosService.php`
- `app/Modules/Documentos/Repositories/DocumentosRepository.php`
- `app/Modules/LegacyCrud/LegacyCrudService.php`
- `app/Modules/LegacyCrud/LegacyCrudRepository.php`

Pruebas unitarias actualizadas:

- `tests/Unit/InventarioTransferServiceTest.php`
- `tests/Unit/InventarioServiceTest.php`
- `tests/Unit/VentasServiceTest.php`
- `tests/Unit/DocumentosServiceTest.php`

### Pruebas y estado de ejecución

Ejecutadas localmente, sin conexión a base:

- PHP lint de los archivos cambiados: **aprobado**.
- `InventarioServiceTest.php`: **8/8**.
- `InventarioTransferServiceTest.php`: **aprobado**.
- `VentasServiceTest.php`: **9/9**.
- `DocumentosServiceTest.php`: **24/24**.

No se ejecutaron migraciones, SQL candidato, pruebas contra MySQL/MariaDB, pruebas concurrentes, ni operaciones sobre datos. No se afirma que la integración esté aprobada.

Matriz de integración **preparada, pendiente de base de pruebas autorizada**:

1. Crear producto y comprobar que la creación por sí sola no aumenta existencias.
2. Ingresar cantidades por el flujo real, cerrar inventario una vez y verificar saldo, movimientos aplicados y rollback ante error.
3. Crear traslado borrador: verificar que el saldo de origen/destino no cambie.
4. Despachar/recibir y repetir cada acción: validar una sola disminución/aumento, estados e historial.
5. Repetir `request_id` con datos iguales y distintos; comprobar recuperación autorizada y rechazo sin revelar datos para ámbitos ajenos.
6. Despachar desde bodega no autorizada, recibir/consultar traslado fuera del ámbito y acceder a un ámbito empresarial distinto; todos deben denegarse.
7. Ejecutar venta y despacho concurrentes contra el mismo saldo; el saldo final no puede ser negativo ni perder actualizaciones.
8. Forzar error entre actualización de existencia e historial y verificar rollback de ambas.
9. Comparar inventario total antes/después del tránsito/recepción y verificar que no se generen ni pierdan unidades.

La suite debe correr únicamente en una base aislada con fixtures restaurables; no usar producción ni inferir éxito a partir de pruebas unitarias simuladas.

### Bloqueos que requieren decisión del propietario

1. Confirmar topología multiempresa real (base por empresa o compartida) y la regla de empresa/sucursal para bodegas. La columna `establecimiento` de `vw_cajas` es la única relación existente usada por el backend.
2. Confirmar si el usuario que despacha debe también tener permiso de recepción/detalle en ambas bodegas, o si se requiere separación de funciones.
3. Confirmar impacto aceptable del bloqueo genérico de `sp_facturar_orden_compra` y autorizar un flujo dedicado para compras.
4. Aportar/autorizar `SHOW CREATE` de rutinas, triggers, permisos y `VERSION()` del servidor destino; los volcados son antiguos y no prueban el despliegue actual.
5. Autorizar una base de pruebas aislada para validar migración, rollback y concurrencia. Hasta entonces, no ejecutar SQL ni integración.
6. Revisar triggers de importación y clientes de base directos antes de instalar el índice único o dar permisos de escritura al nuevo módulo.
7. Resolver duplicados, códigos de producto >10 caracteres, tablas/motores/FK incompatibles y colisiones de nombres reportadas por el preflight.

Artefacto SQL candidato para revisión del propietario: `2026-12-03_procedimientos_inventario_candidatos.sql`. Define una rutina versionada para probar `sp_cerrar_inventario`; no reemplaza la existente y no se ejecutó.
