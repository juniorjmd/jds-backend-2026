# JDS Car Wash Backend V2

Nuevo backend modular de **JDS Car Wash POS + Inventario**, creado para reemplazar progresivamente el backend legacy actual sin romper el frontend existente.

## Ubicación de los archivos del proyecto

- La API arranca en `public/index.php`. Apache usa las reglas de `.htaccess` y el servidor integrado de PHP usa `router.php`.
- `config/database.php` y `.env` configuran la conexión MySQL. Los scripts de mantenimiento versionados se guardan en `storage/sql/`.
- La documentación técnica y de fases se centraliza en el [repositorio jds-docs-2026](https://github.com/juniorjmd/jds-docs-2026). Los scripts ejecutables de mantenimiento y migración permanecen en `storage/sql/`.
- El servidor original se conserva como repositorio legacy independiente; sus referencias e historial se documentan en `jds-docs-2026`. La compatibilidad con solicitudes que envían `action` se implementa aquí, en `app/Bootstrap/Routes.php` y los mapas de `config/`.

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
