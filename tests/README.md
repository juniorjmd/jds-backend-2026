# Tests Structure

Para probar la API por HTTP en Wamp, usa la [suite de Postman](postman/README.md).

Estructura de pruebas organizadas por tipo:

```
tests/
├── Unit/                          # Pruebas unitarias (sin dependencias externas)
│   ├── AuthParametersTest.php     # Validación de parámetros legacy
│   └── AuthServiceTest.php        # Lógica del AuthService
│
├── Integration/                   # Pruebas de integración (requieren BD, servicios externos)
│   ├── DatabaseConnectionTest.php # Conexión y validación de BD desde .env
│   ├── InventoryTransferAuthorizationTest.php # API HTTP y scopes de bodegas en jds_carwash_test
│   └── LegacyCrudPaginationCheck.php # Paginación SQL con tabla temporal en jds_carwash_test
│
├── README.md                      # Este archivo
└── run-tests.php                  # Script para ejecutar todos los tests
```

## Ejecutar tests

### Todos los tests
```bash
php run-tests.php
```

### Solo tests unitarios
```bash
php Unit/AuthParametersTest.php
php Unit/AuthServiceTest.php
```

### Solo tests de integración
```bash
php Integration/DatabaseConnectionTest.php
```

## Descripción de cada test

### Unit/AuthParametersTest.php
✓ Validación de parámetros legacy (_usuario, _password, _llaveSession)  
✓ Detección correcta de acciones en el request  
✓ Prioridad de parámetros (moderno > legacy)  
**Requisitos**: Ninguno (no necesita BD)  

### Unit/AuthServiceTest.php
✓ Login con parámetros legacy  
✓ Loop completo de controller  
✓ Compatibilidad backwards  
**Requisitos**: Ninguno (usa mocks)  

### Integration/DatabaseConnectionTest.php
✓ Conexión a BD MySQL  
✓ Acceso a tablas  
✓ Acceso a vistas  
✓ Existencia de procedimientos almacenados  
**Requisitos**: Lee la conexión desde `.env`; verificar el destino antes de ejecutarla.

### Integration/InventoryTransferAuthorizationTest.php
✓ Autorización por origen y destino, despacho y recepción independientes  
✓ Lectura de traslados pendientes por un usuario autorizado solo en destino  
✓ Detalle de traslado e inventario general con ámbitos diferentes  
✓ Request ID idempotente y payload incompatible  
✓ Saldos físicos y contadores de tránsito después de despachar y recibir  
✓ Cleanup de los medios de pago creados automáticamente por el trigger de establecimiento  

**Requisitos**: Base local `jds_carwash_test` en `127.0.0.1:3307`, usuario
`jds_phase3_test`, y API local en `http://127.0.0.1:8098`. La prueba requiere
las variables `PHASE31_TEST_DB_HOST`, `PHASE31_TEST_DB_PORT`,
`PHASE31_TEST_DB_NAME`, `PHASE31_TEST_DB_USER`,
`PHASE31_TEST_DB_PASSWORD` y `PHASE31_API_BASE_URL`. Se omite si faltan
variables y se niega a operar si la base, host, puerto o usuario no coinciden.
Configurar también `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME` y
`DB_PASSWORD` del proceso PHP que atiende la API; iniciar PHP con
`variables_order=EGPCS` para que Dotenv preserve esas variables de entorno.
Las credenciales deben suministrarse por el entorno, nunca guardarse en el
repositorio ni pasarse como argumentos visibles.

### Integration/LegacyCrudPaginationCheck.php
Valida `LIMIT/OFFSET` y el comportamiento sin paginación usando una tabla
temporal con filas sintéticas. La prueba comprueba primero que la conexión sea
`jds_carwash_test` en `127.0.0.1:3307` con `jds_phase3_test`; no escribe tablas
persistentes y elimina la tabla temporal al finalizar.

Ejecutar directamente desde el backend con las variables de entorno
`PHASE32_TEST_DB_HOST`, `PHASE32_TEST_DB_PORT`, `PHASE32_TEST_DB_NAME`,
`PHASE32_TEST_DB_USER` y `PHASE32_TEST_DB_PASSWORD` configuradas:

```powershell
php tests/Integration/LegacyCrudPaginationCheck.php
```

Ejecutar directamente desde el backend:

```powershell
php tests/Integration/InventoryTransferAuthorizationTest.php
```

No usar `php tests/run-tests.php` para esta validación aislada: ese runner
también ejecuta `DatabaseConnectionTest.php`, que carga `.env`.

## Agregar nuevas pruebas

1. Crear archivo `{NombreDelTest}Test.php` en `Unit/` o `Integration/`
2. Asegurase que el test `exit(0)` al finalizar exitosamente o `exit(1)` si falla
3. El script `run-tests.php` lo ejecutará automáticamente
