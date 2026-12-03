# JDS Car Wash Backend V2

Nuevo backend modular de **JDS Car Wash POS + Inventario**, creado para reemplazar progresivamente el backend legacy actual sin romper el frontend existente.

## Ubicación de los archivos del proyecto

- La API arranca en `public/index.php`. Apache usa las reglas de `.htaccess` y el servidor integrado de PHP usa `router.php`.
- `config/database.php` y `.env` configuran la conexión MySQL. Los scripts de mantenimiento versionados se guardan en `storage/sql/`.
- En el espacio de trabajo compartido, los planes y actas anteriores están en `../miscelaneo/documentacion/backend/` y los volcados locales en `../miscelaneo/exportes/backend/`.
- El repositorio del servidor original está archivado en `../miscelaneo/legacy/`. La compatibilidad con solicitudes que envían `action` se implementa aquí, en `app/Bootstrap/Routes.php` y los mapas de `config/`.

## Objetivo

Este repositorio contiene la nueva arquitectura del backend, orientada a:

- migrar gradualmente la lógica del sistema legacy
- mantener compatibilidad funcional mientras dura la transición
- separar responsabilidades por módulos
- mejorar mantenibilidad, seguridad y escalabilidad

## Estado del proyecto

Actualmente el proyecto ya cuenta con una base funcional:

- Composer + autoload PSR-4
- `public/index.php` como front controller
- `Request`
- `Response`
- `Router`
- `.env` + `Connection`
- `BaseRepository`
- `QueryBuilder`
- soporte base para expresiones y subqueries
- módulo `Auth` parcialmente migrado
  - `login` funcionando
  - `validatekey` funcionando

## Arquitectura

El proyecto sigue esta estructura:

```text
HTTP
→ Router
→ Controller
→ Service
→ Repository
→ Database
