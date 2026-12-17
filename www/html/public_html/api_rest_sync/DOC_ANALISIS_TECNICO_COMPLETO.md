# Análisis Técnico - API REST Sync

**Primer análisis:** 2025-11-10 (versión 1.0.0)
**Actualización:** 2026-12-16 (versión 3.2.2)
**Desarrollador:** César Auris - perucaos@gmail.com

## Índice

- [Resumen](#resumen)
- [Estado de los problemas de 2025](#estado-de-los-problemas-de-2025)
- [Pendientes](#pendientes)
- [Arquitectura](#arquitectura)
- [Integración con el sistema](#integración-con-el-sistema)
- [Seguridad](#seguridad)
- [Rendimiento](#rendimiento)
- [Pruebas](#pruebas)
- [Lista de comprobación](#lista-de-comprobación)

---

## Resumen

API REST en PHP, sin framework, que conecta el ERP SoftLink con WooCommerce.

De los tres problemas críticos encontrados en 2025, **dos están resueltos** (SHA1 e inyección SQL) y queda uno: las actualizaciones de stock y precio no usan transacciones. El otro punto urgente es nuevo: **los logs guardan contraseñas y tokens**.

| Métrica | 2025-11 | 2026-12 |
|---|---|---|
| Pruebas automáticas | 0 | 46 |
| Cobertura de líneas | 0 % | 23 % |
| Rutas documentadas | 10 | 14 |
| Problemas críticos abiertos | 3 | 2 |

La cobertura cuenta también las librerías `Wp*.php`, que no tienen pruebas.

---

## Estado de los problemas de 2025

| # | Problema | Estado |
|---|---|---|
| 1 | Contraseñas con SHA1 | Resuelto: bcrypt, con migración en el primer login |
| 2 | Inyección SQL en `getPost()` y `getProductMeta()` | Resuelto: consultas preparadas y pruebas |
| 3 | Actualizaciones sin transacciones | **Pendiente** |
| 4 | Validación de entrada insuficiente | Resuelto: `Libs/InputFilter.php` |
| 5 | Token en la URL | **Pendiente** |
| 6 | Sin límite de peticiones | Parcial: solo en el login |
| 7 | CORS abierto a todos | **Pendiente** |
| 8 | Sin pruebas automáticas | Resuelto: 46 pruebas, ampliables |
| 9 | Sin paginación | Pendiente, prioridad baja |
| 10 | Sin caché de consultas | Pendiente, prioridad baja |
| 11 | Sin PHPDoc | Parcial: las clases nuevas lo tienen |
| 12 | Código sin uso | Pendiente |

También se corrigió en 2026: borrado de archivos fuera de la caché en `/cache/purge-post`, error 500 en `/product/up-product-description`, y clave de respaldo escrita en `index.php`.

---

## Pendientes

### Prioridad alta

**1. Los logs guardan contraseñas y tokens**

`index.php` escribe el cuerpo completo del login en `access_log.log` y la respuesta, con el token, en `response_log.log`. Las URLs con `?token=` también quedan registradas.

Solución: pasar el texto por `Logger::maskString()` antes de escribirlo. Después, borrar los logs antiguos y cambiar las contraseñas que aparezcan en ellos.

**2. Stock y precio sin transacciones**

Cada actualización escribe en tres sitios. Si falla a medias, los datos quedan inconsistentes.

Solución: `beginTransaction()`, `commit()` y `rollBack()` en `ProductModel`. Cuidado: los métodos tienen varios `return` intermedios y todos deben cerrar la transacción. Conviene añadir una prueba que provoque un fallo a mitad.

Esto también resolvería otro problema: si el producto no existe, la API responde con error, pero deja filas sueltas en `wp_postmeta`.

**3. Claves**

- Usar una `SECRET_KEY` aleatoria de 64 caracteres, distinta en local y producción. La anterior estaba escrita en el código y en la documentación, así que hay que considerarla conocida.
- Cambiar la contraseña del usuario `cesar`, que aparece en los logs y en `generate_user.php`.

### Prioridad media

**4. Token en la cabecera.** Aceptar `Authorization: Bearer` además de `?token=`, cambiar el cliente y retirar después la URL. Puede hacer falta una regla en `.htaccess` para que la cabecera llegue a PHP.

**5. CORS.** Hoy se envía `Access-Control-Allow-Origin: *` desde los controladores, `InitRouter` y `.htaccess`. Si solo llaman a la API otros servidores, CORS no hace falta: se puede quitar.

**6. Códigos HTTP.** El método incorrecto devuelve 200 vacío; falta registrar `Route::methodNotAllowed()` para responder 405. Las excepciones en login y productos responden 404 y deberían ser 500.

**7. Mensajes internos.** Ante una excepción, las rutas de productos devuelven al cliente `$e->getMessage()`, que puede incluir detalles de la base de datos.

**8. Archivos públicos.** El `.htaccess` no impide descargar los `.md`, `.sql` ni `phpunit.xml`. Ver la regla propuesta en [DOC_DEPLOY.md](DOC_DEPLOY.md#proteger-los-archivos-que-no-son-de-la-web).

**9. El sincronizador inicia sesión demasiado.** Los logs muestran hasta 300 logins al día. El token dura 24 horas y se puede reutilizar.

**10. Nombre de un producto inexistente.** Las rutas `up-product-description` responden `error: false` con `rowAffect: 0`. Deberían devolver `error: true`, como stock y precio.

### Prioridad baja

- Eliminar lo que no usa ninguna ruta: `AuthController`, `UserController`, `Libs/Auth.php`, `updateProductStock_ant()`, `test.php` y `generate_user.php`.
- `UserRouter` escribe "No se pudo migrar el hash del usuario" en cada login, aunque no haya error. Quitar esa línea.
- `/user/logout` no hace nada.
- `.htaccess` bloquea URLs que contengan palabras como `eval` o `drop`. Un token puede contenerlas por azar (aproximadamente 1 de cada 14.000) y recibiría 403. Se resuelve con el punto 4.
- `APP_TIMEZONE` no tiene efecto: `Config.php` fija la zona horaria.
- Paginación en `/product/get-poducts-id-softlink` si el catálogo crece mucho.

---

## Arquitectura

```
Cliente (sincronizador, Postman)
   │  HTTPS + ?token=
   ▼
.htaccess ──► index.php
                 ├─ Carga .env y Config/
                 ├─ Registra la petición (access_log)
                 ├─ Lista negra de IPs ──► 403
                 ▼
              InitRouter ──► Route
                 ▼
              Controller
                 ├─ AuthJWT: valida el token ──► 401
                 ├─ InputFilter: valida los datos ──► 400
                 ▼
              Model ──► MariaDB (PDO)
                 │         └─ ProductHistory: registra los cambios
                 ▼
              Respuesta JSON + registro (response_log)
```

| Capa | Función |
|---|---|
| `Routers` | Relacionan ruta y método con un controlador |
| `Controllers` | Autenticación, validación y formato de la respuesta |
| `Models` | Consultas a la base de datos |
| `Libs` | Seguridad, logs y utilidades |
| `Config` | Conexión, constantes y nombres de tablas |

La estructura de carpetas está en [DOC_README.md](DOC_README.md#estructura-del-proyecto).

---

## Integración con el sistema

```
ERP SoftLink ──► Scripts Python ──► solutions-sync-api (Node.js)
                                          │
                                          ▼
                                    api_rest_sync (PHP)
                                          │
                                          ▼
                                 WordPress / WooCommerce
```

**La API escribe en las tablas de WordPress con SQL directo**, sin cargar WordPress. Es rápido, pero tiene consecuencias:

- No se ejecutan los *hooks* de WooCommerce ni de otros plugins.
- La caché no se actualiza sola: para eso están las rutas `/cache/`.
- Una actualización de WooCommerce que cambie sus tablas puede afectar a la API. Pruébala antes en local.

La excepción es `/option/up-tipo-cambio-web-v2`, que sí carga WordPress y el plugin.

---

## Seguridad

| Aspecto | Estado |
|---|---|
| Contraseñas | bcrypt |
| Fuerza bruta en el login | Bloqueo por IP, lista blanca y negra |
| Inyección SQL | Consultas preparadas |
| Validación de entrada | `InputFilter` |
| Firma del token, emisor, audiencia y caducidad | Comprobados y con pruebas |
| Revocar un token | No disponible. Cambiar `SECRET_KEY` los invalida todos |
| Roles | El token incluye `role`, pero ninguna ruta lo comprueba: cualquier usuario activo puede usarlas todas |
| Token en la URL | Pendiente |
| Datos secretos en los logs | Pendiente |
| CORS | Abierto |

---

## Rendimiento

- Cada producto de un lote ejecuta varias consultas. Los lotes grandes tardan más en proporción a su tamaño.
- En los logs revisados, el sincronizador enviaba **un producto por petición**. Agruparlos reduciría peticiones, sobre todo si hoy hace un login para cada una.
- `access_log` y `response_log` ocupan hasta unos 60 MB; los demás logs, hasta 12 MB cada uno.

No hay mediciones de tiempo de respuesta. Los valores del análisis de 2025 eran estimaciones y se han retirado.

---

## Pruebas

| Grupo | Pruebas | Qué cubren |
|---|---|---|
| `unit` | 29 | `InputFilter`, `ClientIp`, `Logger` y validación del token |
| `integration` | 17 | Login, bloqueo, stock, precio, nombre e inyección SQL |

**Sin pruebas:** rutas completas por HTTP, `CacheController`, tipo de cambio y `Wp*.php`.

Los controladores terminan con `exit()`, que detiene PHPUnit. Para probarlos hay que levantar un servidor local y llamarlo por HTTP.

Instrucciones en [DOC_TEST.md](DOC_TEST.md).

---

## Lista de comprobación

### Hecho

- [x] Contraseñas con hash seguro
- [x] Caducidad del token
- [x] Validación de JSON, estructura y tipos
- [x] Consultas preparadas
- [x] Bloqueo por intentos fallidos
- [x] Registro de accesos
- [x] Pruebas automáticas

### Por hacer

- [ ] Ocultar contraseñas y tokens en los logs
- [ ] Transacciones en stock y precio
- [ ] `SECRET_KEY` nueva en local y producción
- [ ] Contraseña nueva para `cesar` y el sincronizador
- [ ] Impedir la descarga de `.md` y `.sql`
- [ ] Token en la cabecera
- [ ] Restringir o quitar CORS
- [ ] Código 405 para métodos incorrectos
- [ ] Comprobar roles, si habrá usuarios con permisos distintos
- [ ] Pruebas HTTP de todas las rutas

---

**Autor del análisis:** Claude (Anthropic)
