# JDS Backend Migration Guide

## Objetivo
Migrar gradualmente el backend legacy `bk.services` a un nuevo backend modular en PHP sin romper el frontend actual.

## Estado actual del proyecto nuevo
El backend nuevo ya tiene:

- composer con autoload PSR-4: `App\\ => app/`
- `public/index.php`
- `Request`
- `Response`
- `Router`
- `.env` + `Connection`
- `BaseRepository`
- `QueryBuilder`
- soporte base para expresiones/subqueries
- módulo `Auth` parcialmente migrado:
  - `login` funcionando
  - `validatekey` funcionando

## Arquitectura obligatoria
Todo módulo nuevo debe seguir esta estructura:

- `Controller`
- `Service`
- `Repository`
- `Queries/` para consultas complejas

Flujo obligatorio:

HTTP
-> Router
-> Controller
-> Service
-> Repository
-> Database

## Reglas obligatorias
1. No escribir SQL en controllers.
2. Repositories solo acceden a base de datos.
3. Services contienen lógica de negocio.
4. Queries complejas deben vivir en `Queries/`.
5. No recrear el monstruo legacy `DATABASE_GENERIC_CONTRUCT_*` en un solo archivo.
6. `QueryBuilder` debe mantenerse pequeño; piezas complejas van en clases auxiliares.
7. Identificadores SQL deben escaparse con backticks.
8. Mantener compatibilidad con el backend legacy mientras dure la migración.
9. No romper `login` ni `validatekey`, que ya funcionan.
10. No exponer DSN, credenciales ni debug en respuestas HTTP.

## Backend legacy a migrar
El backend anterior vive en `services/view/action/` y tiene estos módulos:

- administrator
- csv_manager
- datosiniciales
- documentos
- inventario
- login
- personas
- up_csv
- up_csv_answ
- vehiculos
- ventas

## Mapa de migración
Orden recomendado:

1. Auth
2. DatosIniciales
3. Inventario
4. Ventas
5. Documentos
6. Admin
7. Personas
8. Vehiculos
9. CsvManager

## Auth legacy ya identificado
Acciones relevantes del backend viejo:

- `ef2e1d89937fba9f888516293ab1e19e7ed789a5` -> login
- `16770d92a6a82ee846f7ff23b4c8ad05b69fba03` -> validatekey
- `16770d92a6a82ee8464f678f5f223b4c8ad05b69fba03` -> me
- `RESETEAR_USUARIO_PASS`
- `HIJODELAGRANCHINGADA` -> setpassword

## Login real ya migrado
El login legacy hace esto:

1. recibe usuario y password
2. aplica `sha1(password)`
3. genera `llave = sha1(usuario + fecha)`
4. ejecuta `CALL sp_login(:_usuario, :_pass, :_llave)`
5. interpreta `_result`
6. en éxito llama `sp_actualizar_cuotas_vencidas()`
7. consulta permisos desde `vw_perfil_recurso`

Eso ya está migrado y funcionando en el módulo `Auth`.

## ValidateKey real ya migrado
La validación de llave usa `vw_session` y ya funciona.

## Lo que falta inmediatamente
Terminar el módulo `Auth` con:

- `me`
- `resetpassword`
- `setpassword`
- `AuthContext`

## Convenciones de endpoints nuevos
Endpoints nuevos:

- `/api/auth`
- `/api/auth/login`
- `/api/auth/validatekey`
- `/api/auth/me`

Reglas de URL:

- prefijo obligatorio `/api`
- máximo `/api/modulo/metodo`
- params van en query o JSON body, nunca en path params

## Qué hacer al migrar
1. leer la lógica del módulo legacy
2. identificar tablas, vistas, procedures
3. mover SQL a Repository o Query Object
4. mantener respuesta consistente con `Response::ok()` / `Response::fail()`
5. evitar duplicación

## Definition of done
Una migración de módulo se considera terminada solo si:

- compila
- respeta la arquitectura
- endpoint responde correctamente
- no rompe login existente
- no deja debug activo
- deja código legible y modular

## Política de documentación del workspace

- Toda documentación técnica, funcional, arquitectónica y operativa se guarda
  exclusivamente en el repositorio
  [jds-docs-2026](https://github.com/juniorjmd/jds-docs-2026), rama `main`.
- Este repositorio conserva únicamente README mínimo e instrucciones
  operativas; no crear informes de fase, auditorías, matrices, benchmarks,
  resultados o planes aquí.
- El código PHP y las pruebas ejecutables permanecen en este backend.
- Scripts SQL ejecutables (migraciones, rutinas, triggers, vistas, diagnósticos,
  validaciones y benchmarks) permanecen en `storage/sql/`.
- Los resultados de pruebas y documentación relacionada van a `jds-docs`; sus
  tests ejecutables permanecen en `tests/`.
- No versionar secretos, datos reales, dumps completos, logs ni dependencias
  generadas. `.gitignore` no desrastrea archivos ya versionados.
- No confundir candidato, aplicado en pruebas, instalado en una base y aprobado
  para producción. No ejecutar SQL o migraciones sin autorización y preflight
  del entorno.
- Si `jds-docs` no está disponible, informar el bloqueo; no crear un informe
  temporal en este repositorio.

## Protocolo de cierre obligatorio

- Al cerrar una tarea ejecutar las pruebas correspondientes y registrar resultados
  reales sin declarar pruebas no ejecutadas.
- Publicar únicamente en la rama de trabajo autorizada; no publicar código PHP
  en main ni mezclar cambios ajenos.
- Generar un único informe consolidado en `jds-docs-2026/main`, preservar la
  coordinación funcional cuando cambien contratos y verificar el commit remoto.
- No hacer merges, force push, despliegues, reescritura de historial ni cambios
  sobre bases operativas salvo autorización específica posterior.

## Política de pruebas de aceptación WAMP

Las pruebas de aceptación de la aplicación deben seguir la política canónica
publicada en [jds-docs-2026/AGENTS.md](https://github.com/juniorjmd/jds-docs-2026/blob/main/AGENTS.md#pruebas-de-aceptación-wamp).
No duplicar aquí sus reglas.

## Coordinación obligatoria

Antes de cada tarea, antes de cambiar de fase o intervenir componentes
compartidos y antes de cerrar, consultar las directrices remotas vigentes en
[COORD-CIERRE-001](https://github.com/juniorjmd/jds-docs-2026/blob/main/AGENTS.md#control-obligatorio-de-comunicaciones-coord-cierre-001)
y el [buzón Datos y Seguridad](https://github.com/juniorjmd/jds-docs-2026/blob/main/11-comunicacion/datos-seguridad.md).
Mantener la responsabilidad acordada y coordinar cambios de autenticación
compartida antes de intervenirlos.