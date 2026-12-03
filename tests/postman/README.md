# Suite Postman de JDS Car Wash

Importa la [colección](jds-backend.postman_collection.json) y el [entorno de Wamp](jds-wamp-local.postman_environment.json). Selecciona **JDS Car Wash · Wamp local**. Si ya habías importado el entorno, actualiza su variable `base_url` a `http://jds-backend.test/api`.

1. Ejecuta **Disponibilidad y errores controlados** para comprobar Apache, el router y el formato de las respuestas sin iniciar sesión.
2. Para las consultas protegidas, introduce `login_user` y `login_password` de una cuenta de prueba de la aplicación y ejecuta **Iniciar sesión**. El login guarda `session_token` automáticamente. También puedes rellenarlo con una sesión activa. El login crea una sesión y ejecuta la actualización de cuotas vencidas.
3. En **Consultas y estado**, ejecuta el módulo o la solicitud que quieras comprobar. Rellena los identificadores y las fechas de las solicitudes que dependan de registros concretos.
4. Para probar una escritura, usa registros de prueba, cambia `allow_mutations` a `true` y envía la solicitud individual. Al terminar, vuelve a establecerlo en `false`.

Las pruebas comprueban el estado HTTP y el contrato JSON. En las respuestas legacy con HTTP 200 también comprueban que `error` sea `ok`. La colección conserva las credenciales y el token vacíos en los archivos de importación.

Las acciones reproducen el mapa efectivo de `App\Bootstrap\Routes`. Los alias `datosiniciales` y `datos-iniciales` aparecen en las rutas directas. La devolución de inventario se incluye mediante `STOCK_MOVE_DEVOLUCION` porque Wamp devuelve `METHOD_NOT_FOUND` al codificar el método con tilde en la URL.
