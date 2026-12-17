# API REST Sync - Sistema de Sincronización WooCommerce

API REST para sincronizar datos entre el ERP SoftLink y WooCommerce: productos, precios, stock, tipo de cambio y caché.

**Versión:** 3.2.2 (definida en `Config/App.php`)
**Última revisión de este documento:** 2026-12-16

## Tabla de Contenidos

- [Características](#características)
- [Requisitos](#requisitos)
- [Instalación](#instalación)
- [Configuración](#configuración)
- [Autenticación](#autenticación)
- [Protección del login y listas de IPs](#protección-del-login-y-listas-de-ips)
- [Endpoints](#endpoints)
- [Validación de datos](#validación-de-datos)
- [Estructura del Proyecto](#estructura-del-proyecto)
- [Base de Datos](#base-de-datos)
- [Sistema de Logs](#sistema-de-logs)
- [Pruebas](#pruebas)
- [Códigos de Estado HTTP](#códigos-de-estado-http)
- [Seguridad](#seguridad)
- [Solución de problemas](#solución-de-problemas)
- [Cambios](#cambios)

Otros documentos: [índice](DOC_DOCUMENTATION_INDEX.md).

---

## Características

- **Autenticación JWT** con expiración configurable
- **Contraseñas con bcrypt**: las antiguas en SHA1 se migran solas en el primer login correcto
- **Bloqueo por intentos fallidos** de login, lista blanca y lista negra de IPs
- **Validación de datos** de entrada y consultas SQL preparadas
- **Actualización por lotes** de stock, precios y nombres
- **Historial de cambios** de productos, si existe la tabla del plugin Solu Product Log History
- **Limpieza de caché** de LiteSpeed
- **Logs** con rotación automática
- **Pruebas automáticas** con PHPUnit

---

## Requisitos

- **PHP** 8.0 o superior. Para ejecutar las pruebas, 8.1 o superior
- **Composer** 2
- **MariaDB/MySQL** 10.3 o superior
- **LiteSpeed o Apache** con `mod_rewrite` y `.htaccess` habilitado
- Extensiones de PHP: `pdo_mysql`, `json`, `mbstring`

La ruta `/option/up-tipo-cambio-web-v2` necesita además WordPress y el plugin Solu Currencies Exchange.

---

## Instalación

### 1. Dependencias

La web busca `vendor/` dentro de `api_rest_sync`:

```bash
COMPOSER_VENDOR_DIR=vendor composer install --no-dev --optimize-autoloader
```

Las herramientas de desarrollo pueden estar en otra carpeta. Ver [DOC_TEST.md](DOC_TEST.md).

### 2. Variables de entorno

```bash
cp .env.example .env.development
```

Edita `.env.development`. `index.php` indica qué archivo se carga: `.env.development` o `.env.production`.

### 3. Base de datos

Ejecuta **solo uno**:

| Situación | Archivo |
|---|---|
| Instalación nueva | `auth.sql` |
| Ya existe la tabla antigua `users_auth` | `migracion.sql` |

```bash
mysql -u usuario -p base_datos < auth.sql
```

Haz antes una copia de seguridad. No dejes los archivos `.sql` en la carpeta pública del servidor.

### 4. Servidor web

El `.htaccess` incluido ya configura las rutas y protege las carpetas internas.

### 5. Comprobar

```bash
curl https://tu-dominio.com/api_rest_sync/health-check
```

Para desplegar en el servidor, sigue [DOC_DEPLOY.md](DOC_DEPLOY.md).

---

## Configuración

### Dónde va cada cosa

| Qué | Dónde |
|---|---|
| Claves, contraseñas y lo que cambia entre local y producción | `.env.development` / `.env.production` |
| Nombres de tablas | `Config/Tables.php` |
| Versión y límites por defecto | `Config/App.php` |
| Constantes que leen del `.env` | `Config/Config.php` |

### Variables de entorno

**Principales**

| Variable | Descripción | Por defecto |
|---|---|---|
| `DB_HOST`, `DB_PORT` | Servidor de base de datos | `localhost`, `3306` |
| `DB_NAME`, `DB_USERNAME`, `DB_PASSWORD` | Base de datos y acceso | Definir siempre |
| `DB_PREFIX` | Prefijo de las tablas de WordPress | `wp_` |
| `SECRET_KEY` | Clave para firmar los tokens. **Obligatoria**: sin ella la API responde 500 | Ninguno |
| `EXPIRE_TOKEN_JWT` | Duración del token, en horas | `24` |
| `APP_BASEPATH` | Ruta base de la API | `/api_rest_sync/` |

**Seguridad**

| Variable | Descripción | Por defecto |
|---|---|---|
| `LOGIN_MAX_ATTEMPTS` | Fallos permitidos antes de bloquear la IP | `5` |
| `LOGIN_WINDOW_MINUTES` | Periodo en el que se cuentan los fallos | `15` |
| `LOGIN_BLOCK_HOURS` | Duración del bloqueo | `24` |
| `LOGIN_IP_WHITELIST` | IPs que no se bloquean por fallar el login | Vacío |
| `IP_BLACKLIST` | IPs que no pueden usar ninguna ruta | Vacío |
| `TRUSTED_PROXIES` | Proxies de confianza. Ver [Cloudflare](#cloudflare-y-trusted_proxies) | Vacío |
| `LOGIN_HISTORY_DAYS` | Días que se guarda el historial de accesos | `30` |
| `LOGIN_HISTORY_MAX_ROWS` | Máximo de filas del historial | `200000` |
| `LOGIN_CLEANUP_PERCENT` | Porcentaje de logins que limpian el historial | `2` |

**Otras**

| Variable | Descripción | Por defecto |
|---|---|---|
| `TIPO_CAMBIO_MIN`, `TIPO_CAMBIO_MAX` | Rango aceptado para el tipo de cambio | `1`, `10` |
| `CACHE_PATH`, `DOMAIN_NAME` | Carpeta de caché de LiteSpeed y dominio | Necesarias para las rutas de caché |
| `JWT_ISSUER`, `JWT_AUDIENCE` | Emisor y audiencia del token | `api_rest_sync`, `api_rest_sync_clients` |
| `LOG_PATH` | Carpeta de los logs de `Logger` | `Logs/` |
| `LOG_MAX_SIZE_MB`, `LOG_MAX_FILES`, `LOG_MAX_LINE` | Rotación de los logs de `Logger` | `2`, `5`, `2000` |

`EXPIRE_TOKEN` solo la usa la autenticación antigua. `APP_TIMEZONE` no tiene efecto ahora: `Config/Config.php` fija `America/Lima`.

> **Cuidado con los espacios.** Un valor con espacios y sin comillas impide leer el `.env` y toda la API responde 500.
> Escribe `IP1,IP2` o `"IP1, IP2"`.

---

## Autenticación

```
1. POST /user/login  → devuelve un token
2. Añadir ?token=... a las rutas protegidas
3. El token caduca a las 24 horas (EXPIRE_TOKEN_JWT)
```

**Petición**

```json
{
  "user": "tu_usuario",
  "password": "tu_password"
}
```

**Respuesta (200)**

```json
{
  "status": "ok",
  "result": [],
  "application_date": "2026-12-16 20:19:44",
  "token": "eyJ...",
  "expiration_token": "2026-12-17 20:19:44",
  "requestId": "req_..."
}
```

**Contenido del token**

```json
{
  "iss": "api_rest_sync",
  "aud": "api_rest_sync_clients",
  "iat": 1797470384,
  "nbf": 1797470384,
  "exp": 1797556784,
  "jti": "identificador_unico",
  "data_user": {
    "id": 1,
    "user": "tu_usuario",
    "email": "usuario@example.com",
    "role": "admin"
  }
}
```

El contenido de un token se puede leer sin la clave. No incluyas en él datos secretos.

La API **solo** acepta el token en la URL (`?token=`). La cabecera `Authorization: Bearer` no está implementada.

---

## Protección del login y listas de IPs

- Tras 5 fallos en 15 minutos, la IP queda bloqueada 24 horas y recibe **429**, aunque después use la contraseña correcta.
- Un login correcto reinicia el conteo.
- El mensaje de error no revela si el usuario existe.

| Lista | Efecto |
|---|---|
| `LOGIN_IP_WHITELIST` | No se bloquea por fallos de login. Sigue necesitando usuario y contraseña |
| `IP_BLACKLIST` | Recibe **403** en todas las rutas, incluso con un token válido |
| En las dos | Gana la lista blanca |

```env
LOGIN_IP_WHITELIST=192.168.1.50,192.168.1.51
IP_BLACKLIST=203.0.113.10,198.51.100.0/24
```

**Desbloquear una IP:**

```sql
DELETE FROM solu_async_api_ip_blocks WHERE ip = '203.0.113.10';
```

**Al cambiar la contraseña** del usuario del sincronizador, cámbiala en los dos sitios a la vez. Si no, sus IPs se irán bloqueando y la sincronización se detendrá.

### Cloudflare y TRUSTED_PROXIES

Con un proxy como Cloudflare delante, quien se conecta al servidor es el proxy. La IP del visitante llega en la cabecera `X-Forwarded-For`, pero **cualquiera puede inventar esa cabecera**. `TRUSTED_PROXIES` indica de qué servidores se puede creer.

1. La API mira quién se conecta directamente.
2. Si esa IP **no** está en `TRUSTED_PROXIES`, usa esa misma e ignora la cabecera.
3. Si **sí** está, lee la cabecera de derecha a izquierda y toma la primera IP que no sea un proxy de confianza.

| Se conecta | `X-Forwarded-For` | `TRUSTED_PROXIES` | IP que usa la API |
|---|---|---|---|
| `203.0.113.10` | Ninguna | Vacío | `203.0.113.10` |
| `203.0.113.10` | `1.1.1.1` (inventada) | Vacío | `203.0.113.10` |
| `172.68.10.5` | `203.0.113.10` | Vacío | `172.68.10.5` (la del proxy) |
| `172.68.10.5` | `203.0.113.10` | Rangos de Cloudflare | `203.0.113.10` |

Esa IP es la que se usa para el bloqueo de login, la lista blanca y la lista negra.

**En local**, déjalo vacío.

**En producción con Cloudflare**, pon sus rangos en `.env.production`, en una sola línea y sin espacios:

```env
TRUSTED_PROXIES=173.245.48.0/20,103.21.244.0/22,103.22.200.0/22,103.31.4.0/22,141.101.64.0/18,108.162.192.0/18,190.93.240.0/20,188.114.96.0/20,197.234.240.0/22,198.41.128.0/17,162.158.0.0/15,104.16.0.0/13,104.24.0.0/14,172.64.0.0/13,131.0.72.0/22,2400:cb00::/32,2606:4700::/32,2803:f800::/32,2405:b500::/32,2405:8100::/32,2a06:98c0::/29,2c0f:f248::/32
```

Lista oficial: [cloudflare.com/ips](https://www.cloudflare.com/ips/). Consultada el 2026-12-16; revísala de vez en cuando.

**Configuración del servidor:**

- **Cloudflare, sección DNS:** con la nube naranja el tráfico pasa por el proxy; con la gris (solo DNS) va directo al servidor.
- **LiteSpeed, *Use Client IP in Header*:** con la nube naranja, usa **Trusted IP Only** y añade los rangos de Cloudflare como IPs de confianza. Con **Yes**, alguien que llegue directamente al servidor podría inventarse la IP y evitar el bloqueo.

**Comprobarlo:** haz un login en producción y mira la última línea de `Logs/auth.log`. El campo `ip` debe mostrar tu IP pública, no una de Cloudflare.

```bash
tail -n 1 Logs/auth.log
```

`access_log.log` no sirve para esto: registra siempre quién se conecta directamente al servidor.

> **Nunca uses `0.0.0.0/0`.** Confiarías en todos y cualquiera podría falsear su IP.
> Si hay un proxy y `TRUSTED_PROXIES` está vacío, 5 fallos de una persona pueden bloquear el login de todos.

---

## Endpoints

Ejemplos completos de petición y respuesta en [DOC_API_COLLECTION.md](DOC_API_COLLECTION.md).

| Método | Ruta | Token | Descripción |
|---|---|---|---|
| GET | `/health-check` | No | Estado de la API. No comprueba la base de datos |
| POST | `/user/login` | No | Obtener token |
| GET | `/user/user` | Sí | Datos del usuario del token |
| GET | `/product/get-poducts-id-softlink` | Sí | Productos con SKU |
| POST | `/product/up-product-stock` | Sí | Actualizar stock (lista) |
| POST | `/product/up-product-price` | Sí | Actualizar precios (lista) |
| POST | `/product/up-product-description` | Sí | Actualizar el nombre de un producto |
| POST | `/product/up-product-description-v3` | Sí | Actualizar nombres (lista) |
| POST | `/option/up-tipo-cambio-web` | Sí | Tipo de cambio, plugin WOOCS |
| POST | `/option/up-tipo-cambio-web-v2` | Sí | Tipo de cambio, Solu Currencies Exchange |
| GET | `/cache/cleanner-all-cache` | Sí | Limpiar toda la caché |
| GET | `/cache/purge-frontpage` | Sí | Limpiar la caché de la portada |
| POST | `/cache/purge-post` | Sí | Limpiar la caché de un producto o página |
| POST | `/cache/purge-posts` | Sí | Limpiar la caché de varios |

`get-poducts-id-softlink` y `cleanner-all-cache` se escriben así en el código; no los corrijas en el cliente.

`/user/test` y `/product/test` son rutas de prueba. `/user/logout` existe, pero no hace nada: un token sigue siendo válido hasta que caduca.

---

## Validación de datos

`Libs/InputFilter.php` comprueba el formato de cada dato. Lo que evita la inyección SQL son las **consultas preparadas** de los modelos; el filtro es una segunda barrera.

| Campo | Acepta |
|---|---|
| `post_id` | Entero mayor que cero |
| `stock_act` | Número, también negativo |
| `precio_venta` | Número de cero en adelante |
| `cod_prod` | Letras sin tilde, números, espacio y `. _ - /`. Máximo 50 caracteres |
| `nom_prod` | Texto de hasta 255 caracteres, sin HTML |
| `tipo_cambio` | Número entre 1 y 10 |
| `currency_code` | Tres letras mayúsculas, por ejemplo `PEN` |

Los números pueden llegar como número (`50`) o como texto (`"50"`).

En las rutas que reciben listas, **un elemento incorrecto no detiene a los demás**. La respuesta es 200 y ese elemento lleva `error: true` y el motivo en `msg_error`. El cliente debe revisar `error` en cada elemento, no solo el código HTTP.

Al escribir una consulta nueva:

```php
// BIEN
$stmt = $db->prepare('SELECT * FROM ' . Tables::WP_POSTS . ' WHERE ID = ?');
$stmt->execute([$id]);

// MAL
$db->prepare("SELECT * FROM wp_posts WHERE ID = {$id}");
```

---

## Estructura del Proyecto

```
api_rest_sync/
├── Config/
│   ├── App.php                  # Versión y límites por defecto
│   ├── Config.php               # Constantes que leen del .env
│   ├── Database.php             # Conexión PDO
│   └── Tables.php               # Nombres de las tablas
├── Controllers/
│   ├── AuthJWTController.php    # Login y usuario
│   ├── CacheController.php      # Caché de LiteSpeed
│   ├── OptionController.php     # Tipo de cambio v2
│   ├── OptionWebController.php  # Tipo de cambio v1 (WOOCS)
│   ├── ProductController.php    # Productos
│   ├── AuthController.php       # Sin uso (autenticación antigua)
│   └── UserController.php       # Sin uso
├── Models/
│   ├── OptionModel.php
│   ├── OptionPcbyteModel.php
│   ├── ProductModel.php
│   └── UserModel.php
├── Routers/                     # InitRouter, Product, Cache, User y Option
├── Libs/
│   ├── AuthJWT.php              # Login y validación del token
│   ├── LoginGuard.php           # Bloqueo por intentos fallidos
│   ├── ClientIp.php             # IP real, lista blanca y negra
│   ├── InputFilter.php          # Validación de datos
│   ├── Logger.php, Solulog.php  # Logs
│   ├── ProductHistory.php       # Historial de cambios de productos
│   ├── Route.php                # Enrutador
│   ├── UtilHelper.php           # Formato de las respuestas
│   └── Wp*.php                  # Ayudas para usar WordPress
├── Scripts/listRouter.php       # Lista las rutas en consola
├── Tests/                       # Pruebas PHPUnit (no subir a producción)
├── Logs/                        # Ver Logs/README.md
├── index.php                    # Punto de entrada
├── phpunit.xml                  # Configuración de las pruebas
├── auth.sql, migracion.sql      # Tablas (no subir a producción)
└── composer.json, composer.lock
```

---

## Base de Datos

### Tablas de la API

| Tabla | Uso |
|---|---|
| `solu_async_api_users_auth` | Usuarios de la API |
| `solu_async_api_login_attempts` | Historial de accesos |
| `solu_async_api_ip_blocks` | IPs bloqueadas |

La definición completa está en `auth.sql`. Las contraseñas se guardan con `password_hash()` (bcrypt).

**Crear el hash de una contraseña nueva:**

```bash
php -r 'echo password_hash(trim(fgets(STDIN)), PASSWORD_DEFAULT), PHP_EOL;'
```

Escribe la contraseña y pulsa Enter. Guarda el resultado en la columna `password` y pon `active` en `1`.

### Tablas de WordPress y plugins

| Tabla | Uso |
|---|---|
| `wp_posts` | Nombre de los productos |
| `wp_postmeta` | SKU, precio y stock |
| `wp_wc_product_meta_lookup` | Tabla de búsqueda de WooCommerce |
| `wp_options` | Configuración de WOOCS |
| `wp_solu_currencies_exchange` | Tipo de cambio (Solu Currencies Exchange) |
| `wp_solu_product_log_history` | Historial de cambios, si existe |

Cambiar un nombre en `Config/Tables.php` no renombra la tabla: hay que ejecutar también un `RENAME TABLE`.

---

## Sistema de Logs

| Archivo | Contenido |
|---|---|
| `access_log.log` | Peticiones |
| `response_log.log` | Respuestas |
| `error.log` | Errores |
| `auth.log` | Accesos, bloqueos y limpieza del historial |
| `history.log` | Cambios de productos |
| `info.log` | Información general |

Cada respuesta lleva la cabecera `X-Request-ID`, que permite encontrarla en los logs.

> **`access_log` y `response_log` contienen contraseñas y tokens completos.** Trátalos como datos secretos.

Más detalles en [Logs/README.md](Logs/README.md).

---

## Pruebas

46 pruebas con PHPUnit: 29 sin base de datos y 17 con una base de datos exclusiva para pruebas.

```bash
$COMPOSER_VENDOR_DIR/bin/phpunit --testdox
```

Preparación y errores frecuentes en [DOC_TEST.md](DOC_TEST.md).

---

## Códigos de Estado HTTP

| Código | Cuándo |
|---|---|
| 200 | Petición procesada. En las listas, revisa `error` en cada elemento |
| 400 | JSON mal formado o datos incorrectos |
| 401 | Credenciales incorrectas, o token ausente, inválido o caducado |
| 403 | IP en la lista negra, o petición bloqueada por el `.htaccess` |
| 404 | La ruta no existe, o hubo una excepción en login o productos (ver `error.log`) |
| 429 | IP bloqueada por intentos fallidos. `retry_after` indica los segundos |
| 500 | Error del servidor o de configuración |

**Método incorrecto:** la API responde **200 con el cuerpo vacío**, no 405. Si recibes una respuesta vacía, comprueba si la ruta es GET o POST.

**Formato de los errores**

```json
{
  "status": "error",
  "result": [],
  "application_date": "2026-12-16 20:19:44",
  "error_id": "401",
  "error_msg": "No esta autenticado",
  "requestId": "req_..."
}
```

---

## Seguridad

Antes de publicar:

1. **`SECRET_KEY` única y larga**, distinta en local y producción. Genera una y pega el resultado en el `.env`:
   ```bash
   php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
   ```
   Al cambiarla, todos los tokens anteriores dejan de servir.
2. **HTTPS obligatorio**: el token viaja en la URL.
3. **No subas** los archivos indicados en [DOC_DEPLOY.md](DOC_DEPLOY.md#2-qué-subir).
4. **Permisos del `.env`**: `chmod 600 .env.production`. El propietario debe ser el usuario con el que corre PHP.
5. **Dependencias**: actualiza en local con `composer update`, ejecuta las pruebas y sube `composer.lock`. En el servidor usa solo `composer install`.

Los puntos pendientes están en [DOC_ANALISIS_TECNICO_COMPLETO.md](DOC_ANALISIS_TECNICO_COMPLETO.md#pendientes).

---

## Solución de problemas

| Problema | Causa y solución |
|---|---|
| 500 con cuerpo vacío y sin `X-Request-ID` | Falta `vendor/` en el proyecto, o hay un espacio sin comillas en el `.env` |
| 500 con `Error de configuracion del servidor` | Falta `SECRET_KEY` |
| 404 con cuerpo vacío en el login | Excepción interna, por ejemplo una tabla que no existe. Mira `Logs/error.log` |
| 429 en el login | IP bloqueada. Ver [cómo desbloquearla](#protección-del-login-y-listas-de-ips) |
| 403 en todas las rutas | IP en `IP_BLACKLIST` |
| 200 con cuerpo vacío | Método HTTP incorrecto (GET en vez de POST, o al revés) |
| 404 en todas las rutas | `mod_rewrite` desactivado o `APP_BASEPATH` incorrecto |
| `Database connection failed` | Revisa los datos `DB_` y que el servidor esté en marcha |
| No se crean los logs | El usuario de PHP no puede escribir en `Logs/` |

---

## Cambios

### Diciembre de 2026

- Protección del login: bloqueo por intentos, lista blanca y lista negra de IPs
- Contraseñas migradas de SHA1 a bcrypt en el primer login
- Tablas de la API con el prefijo `solu_async_api_`
- Constantes y nombres de tablas centralizados en `Config/`
- Validación de datos con `InputFilter`
- Corregida la inyección SQL en `getPost()` y `getProductMeta()`
- Corregido el borrado de archivos fuera de la caché en `/cache/purge-post`
- Corregido el error 500 de `/product/up-product-description`
- `SECRET_KEY` pasa a ser obligatoria
- 46 pruebas automáticas

### 1.0.0 (2025-11-02)

- Autenticación JWT
- Rutas de productos, usuarios y opciones
- Logs de peticiones y respuestas con rotación

---

## Licencia y contacto

Proyecto privado. Todos los derechos reservados.

**Desarrollador:** César Auris - perucaos@gmail.com

## Referencias

- [PHP JWT Library](https://github.com/firebase/php-jwt)
- [WooCommerce REST API](https://woocommerce.github.io/woocommerce-rest-api-docs/)
- [WordPress Database Schema](https://codex.wordpress.org/Database_Description)
