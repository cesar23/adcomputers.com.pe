# API REST Sync - Colección de Endpoints

Referencia de todas las rutas, con ejemplos para Postman, Insomnia o Thunder Client.

## Contenido

- [Variables](#variables)
- [Estado](#estado)
- [Usuarios](#usuarios)
- [Productos](#productos)
- [Tipo de cambio](#tipo-de-cambio)
- [Caché](#caché)
- [Respuestas de error](#respuestas-de-error)
- [Scripts de Postman](#scripts-de-postman)
- [Depuración](#depuración)

---

## Variables

| Variable | Valor |
|---|---|
| `url_api` | `https://adcomputers.local`, sin barra final |
| `API_USER` | Usuario de la API |
| `API_PASSWORD` | Contraseña. Márcala como *secret* en Postman |
| `token_web` | Se rellena sola con el script de login |

Crea un entorno de Postman por cada sitio. Solo cambian los valores de estas variables.

En las peticiones POST envía la cabecera `Content-Type: application/json`.

Todas las respuestas JSON incluyen `requestId`. En los ejemplos se omite para abreviar.

### Peticiones de la colección

| En Postman | Ruta |
|---|---|
| 0 - health | [`/health-check`](#health-check) |
| 1 - login server | [`/user/login`](#login) |
| 2 - getSkus | [`/product/get-poducts-id-softlink`](#productos-con-sku) |
| 3 - update descripcion | [`/product/up-product-description-v3`](#actualizar-varios-nombres) |
| 4 - update price | [`/product/up-product-price`](#actualizar-precios) |
| 5 - update stock | [`/product/up-product-stock`](#actualizar-stock) |
| 6 - update TipoCambio | [`/option/up-tipo-cambio-web`](#v1---plugin-woocs) |
| 6 - update TipoCambio V2 | [`/option/up-tipo-cambio-web-v2`](#v2---solu-currencies-exchange) |
| 7.1 - cleaanerCacheAll | [`/cache/cleanner-all-cache`](#limpiar-toda-la-caché) |
| 7.2 purge Home | [`/cache/purge-frontpage`](#limpiar-la-portada) |
| 7.3 purge post | [`/cache/purge-post`](#limpiar-un-producto-o-página) |

---

## Estado

### Health Check

**GET** `{{url_api}}/api_rest_sync/health-check`

```json
{"status": "ok"}
```

No comprueba la base de datos. Para eso, prueba un login.

---

## Usuarios

### Login

**POST** `{{url_api}}/api_rest_sync/user/login`

```json
{
  "user": "{{API_USER}}",
  "password": "{{API_PASSWORD}}"
}
```

**200**

```json
{
  "status": "ok",
  "result": [],
  "application_date": "2026-12-16 20:19:44",
  "token": "eyJ...",
  "expiration_token": "2026-12-17 20:19:44"
}
```

**401 - Credenciales incorrectas**

```json
{
  "status": "error",
  "result": [],
  "application_date": "2026-12-16 20:19:44",
  "error_id": "401",
  "error_msg": "Usuario o contrasena incorrectos. Intentos restantes: 4 de 5",
  "max_attempts": 5,
  "remaining_attempts": 4
}
```

**429 - IP bloqueada**

```json
{
  "status": "error",
  "result": [],
  "application_date": "2026-12-16 20:19:44",
  "error_id": "429",
  "error_msg": "IP bloqueada por superar el maximo de 5 intentos fallidos. Intente nuevamente despues de 2026-12-17 20:19:44",
  "max_attempts": 5,
  "blocked_until": "2026-12-17 20:19:44",
  "retry_after": 86400
}
```

### Usuario actual

**GET** `{{url_api}}/api_rest_sync/user/user?token={{token_web}}`

```json
{
  "id": 1,
  "user": "tu_usuario",
  "email": "usuario@example.com",
  "role": "admin"
}
```

---

## Productos

### Productos con SKU

**GET** `{{url_api}}/api_rest_sync/product/get-poducts-id-softlink?token={{token_web}}`

```json
{
  "status": "ok",
  "result": [
    {"post_id": 123, "sku": "SKU001"},
    {"post_id": 124, "sku": "SKU002"}
  ],
  "application_date": "2026-12-16 20:19:44",
  "rowCount": 2
}
```

### Actualizar stock

**POST** `{{url_api}}/api_rest_sync/product/up-product-stock?token={{token_web}}`

```json
[
  {"stock_act": 50, "cod_prod": "SKU001", "post_id": 123},
  {"stock_act": 0, "cod_prod": "SKU002", "post_id": 124}
]
```

- Con stock mayor que cero, el producto queda `instock`. Con cero o negativo, `outofstock`.
- Actualiza `_stock`, `_stock_status` y `wp_wc_product_meta_lookup`.

**200**

```json
{
  "status": "ok",
  "result": [
    {
      "rowCount": 0,
      "rowAffect": 1,
      "post_id": 123,
      "cod_prod": "SKU001",
      "error": false,
      "msg_error": "",
      "rows": []
    }
  ],
  "application_date": "2026-12-16 20:19:44"
}
```

**Si un elemento falla**, los demás se procesan igualmente y el código sigue siendo 200:

```json
{
  "rowCount": 0,
  "rowAffect": 0,
  "post_id": 124,
  "cod_prod": "SKU002",
  "error": true,
  "msg_error": "stock_act debe ser un numero",
  "rows": []
}
```

#### Qué significa cada campo

| Campo | Significado |
|---|---|
| `error` | `true` si ese elemento falló. Revísalo siempre |
| `msg_error` | Motivo del fallo. Vacío si no hubo |
| `rowAffect` | Filas **encontradas** en la última consulta. Es `1` aunque el valor enviado ya fuera el mismo |
| `rowCount` | Siempre `0` en estas rutas. No lo uses |
| `post_id`, `cod_prod` | Se devuelven como se enviaron: `"1939"` como texto, `1939` como número |
| `rows` | Siempre vacío en estas rutas |

**Si el producto no existe**, stock y precio devuelven `error: true`. Aun así dejan filas sueltas en `wp_postmeta`, así que comprueba antes el `post_id` con [Productos con SKU](#productos-con-sku).

### Actualizar precios

**POST** `{{url_api}}/api_rest_sync/product/up-product-price?token={{token_web}}`

```json
[
  {"precio_venta": 99.99, "cod_prod": "SKU001", "post_id": 123},
  {"precio_venta": "149.50", "cod_prod": "SKU002", "post_id": 124}
]
```

- Actualiza `_price`, `_regular_price` y el precio mínimo y máximo de `wp_wc_product_meta_lookup`.
- La respuesta tiene el mismo formato que la de stock.

### Actualizar el nombre de un producto

**POST** `{{url_api}}/api_rest_sync/product/up-product-description?token={{token_web}}`

```json
{"nom_prod": "Nuevo nombre", "cod_prod": "SKU001", "post_id": 123}
```

`cod_prod` es opcional en esta ruta. En la respuesta, `result` es un objeto y no una lista.

### Actualizar varios nombres

**POST** `{{url_api}}/api_rest_sync/product/up-product-description-v3?token={{token_web}}`

```json
[
  {
    "nom_prod": "ADAPTADOR TP-LINK DE RED USB 3.0 GIGABIT UE300 v 2",
    "cod_prod": "003904",
    "post_id": "1939"
  }
]
```

**200**

```json
{
  "status": "ok",
  "result": [
    {
      "rowCount": 0,
      "rowAffect": 1,
      "post_id": "1939",
      "cod_prod": "003904",
      "error": false,
      "msg_error": "",
      "rows": []
    }
  ],
  "application_date": "2026-12-16 20:15:44"
}
```

- A pesar del nombre de la ruta, cambia el **título** del producto, no su descripción.
- No admite HTML.
- **Si el producto no existe, responde `error: false` con `rowAffect: 0`.** En las rutas de nombres, comprueba también que `rowAffect` sea `1`.

---

## Tipo de cambio

### v1 - Plugin WOOCS

**POST** `{{url_api}}/api_rest_sync/option/up-tipo-cambio-web?token={{token_web}}`

```json
{"tipo_cambio": "3.85"}
```

**200**

```json
{
  "status": "ok",
  "result": [
    {
      "rowCount": 1,
      "rowAffect": 1,
      "error": false,
      "msg_error": "",
      "rows": [
        {"currency": "PER", "rate_anterior": 3.5, "rate_nuevo": 3.85, "sin_cambios": false}
      ]
    }
  ],
  "application_date": "2026-12-16 20:19:44"
}
```

- Cambia solo el valor de la moneda `PER` dentro de la opción `woocs`. El resto de la configuración se conserva.
- Si el valor ya era el mismo, responde `sin_cambios: true`.

### v2 - Solu Currencies Exchange

**POST** `{{url_api}}/api_rest_sync/option/up-tipo-cambio-web-v2?token={{token_web}}`

```json
{"tipo_cambio": "3.85", "currency_code": "PEN"}
```

- **`currency_code` es obligatorio**: tres letras mayúsculas.
- Necesita WordPress y el plugin instalados en el mismo servidor.
- `result` es una lista con `rowAffect`, `error` y `msg_error`.

En las dos versiones, `tipo_cambio` debe estar entre 1 y 10. El rango se cambia con `TIPO_CAMBIO_MIN` y `TIPO_CAMBIO_MAX`.

---

## Caché

Necesitan `CACHE_PATH` y `DOMAIN_NAME` en el `.env`. Solo tienen efecto en un servidor LiteSpeed.

### Limpiar toda la caché

**GET** `{{url_api}}/api_rest_sync/cache/cleanner-all-cache?token={{token_web}}`

### Limpiar la portada

**GET** `{{url_api}}/api_rest_sync/cache/purge-frontpage?token={{token_web}}`

### Limpiar un producto o página

**POST** `{{url_api}}/api_rest_sync/cache/purge-post?token={{token_web}}`

Envía **una** de estas opciones:

```json
{"post_id": 123}
```

```json
{"post_url": "https://tu-dominio.com/product/laptop/"}
```

```json
{"product_id": 123, "product_slug": "laptop"}
```

**200**

```json
{
  "status": "success",
  "message": "Caché del post/producto limpiada correctamente (Producto ID: 123, Slug: laptop)",
  "details": {
    "type": "post",
    "identifier": "Producto ID: 123, Slug: laptop",
    "tags_purged": ["post_123", "product_123"],
    "files_deleted": 1
  }
}
```

`tags_purged` está abreviado. Esta ruta y la de portada responden `"success"`, no `"ok"`.

### Limpiar varios

**POST** `{{url_api}}/api_rest_sync/cache/purge-posts?token={{token_web}}`

```json
{"post_ids": [123, 124]}
```

```json
{"post_urls": ["/product/laptop", "/product/mouse"]}
```

**200**

```json
{
  "status": "ok",
  "message": "Caché de 2 posts limpiada correctamente",
  "details": {"posts_count": 2, "tags_count": 4}
}
```

En las rutas de caché, los errores llevan el texto en `message` y no en `error_msg`.

---

## Respuestas de error

| Código | Ejemplo de `error_msg` | Causa |
|---|---|---|
| 400 | `Debe enviar una lista JSON, por ejemplo [{...}]` | Cuerpo mal formado |
| 400 | `tipo_cambio debe ser un numero entre 1 y 10` | Dato fuera de rango |
| 401 | `No esta autenticado` | Falta el token |
| 401 | `Token expirado, inicie sesion nuevamente` | Token caducado |
| 401 | `Token invalido` | Token alterado o firmado con otra clave |
| 403 | `Acceso denegado` | IP en la lista negra |
| 429 | `IP bloqueada por superar el maximo...` | Demasiados fallos de login |
| 500 | `Error de configuracion del servidor` | Falta `SECRET_KEY` |

**Ruta inexistente (404)** tiene otro formato:

```json
{"Error": "404 Recurso no encontrado"}
```

**Método incorrecto**, por ejemplo GET en una ruta POST: responde **200 con el cuerpo vacío**.

---

## Scripts de Postman

### Login: guardar el token

En la pestaña *Scripts > Post-response* de la petición de login:

```javascript
pm.test("Login correcto", () => pm.response.to.have.status(200));

if (pm.response.code === 200) {
    pm.environment.set("token_web", pm.response.json().token);
}
```

### Pruebas comunes de la colección

```javascript
pm.test("Código 200", () => pm.response.to.have.status(200));

pm.test("La respuesta es JSON y no está vacía", () => {
    pm.expect(pm.response.headers.get("Content-Type")).to.include("application/json");
    pm.expect(pm.response.text()).to.not.be.empty;
});

pm.test("Ningún elemento con error", () => {
    const { result } = pm.response.json();
    const fallidos = Array.isArray(result) ? result.filter(r => r.error) : [];
    pm.expect(fallidos).to.eql([]);
});
```

No compares la cabecera completa con `application/json; charset=UTF-8`: la API puede enviar `utf-8` en minúsculas y la prueba fallaría.

### No automatices el login en cada petición

Haz el login a mano cuando caduque el token. Un script que reintente con una contraseña incorrecta bloquearía tu IP al quinto fallo.

---

## Depuración

Cada respuesta incluye la cabecera `X-Request-ID`. Búscala en los logs:

```bash
grep -h "req_6907a5a036eb75.23645529" Logs/*.log
```

**No pegues tokens reales en páginas web** como jwt.io: quien tenga un token vigente puede usar la API. Para ver el contenido en tu equipo:

```bash
php -r 'echo base64_decode(strtr(explode(".", $argv[1])[1], "-_", "+/")), PHP_EOL;' "$TOKEN"
```

---

Documentación completa: [DOC_README.md](DOC_README.md)
