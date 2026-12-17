# Quick Start - API REST Sync

Guía rápida para empezar a usar la API. Documentación completa en [DOC_README.md](DOC_README.md).

---

## 1. Instalar

```bash
COMPOSER_VENDOR_DIR=vendor composer install --no-dev --optimize-autoloader
cp .env.example .env.development
```

## 2. Configurar

Edita `.env.development`:

```env
DB_HOST=localhost
DB_PORT=3306
DB_NAME=tu_base_datos
DB_USERNAME=tu_usuario
DB_PASSWORD=tu_password
SECRET_KEY=pega_aqui_una_clave_larga
```

Genera la `SECRET_KEY`, que es obligatoria:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Crea las tablas. En una instalación nueva:

```bash
mysql -u tu_usuario -p tu_base_datos < auth.sql
```

Si ya tenías la tabla `users_auth`, usa `migracion.sql` en lugar de `auth.sql`.

## 3. Comprobar

```bash
API="https://tu-dominio.com/api_rest_sync"
curl "$API/health-check"
```

```json
{"status":"ok","requestId":"req_..."}
```

## 4. Obtener el token

```bash
curl -X POST "$API/user/login" \
  -H 'Content-Type: application/json' \
  -d '{"user":"tu_usuario","password":"tu_password"}'
```

Copia el valor de `token`:

```bash
TOKEN="eyJ..."
```

> Tras 5 intentos fallidos, la IP se bloquea 24 horas. Para pruebas, añade la tuya a `LOGIN_IP_WHITELIST`.

## 5. Usar la API

```bash
# Productos con SKU
curl "$API/product/get-poducts-id-softlink?token=$TOKEN"

# Stock
curl -X POST "$API/product/up-product-stock?token=$TOKEN" \
  -H 'Content-Type: application/json' \
  -d '[{"stock_act":50,"cod_prod":"SKU001","post_id":123}]'

# Precio
curl -X POST "$API/product/up-product-price?token=$TOKEN" \
  -H 'Content-Type: application/json' \
  -d '[{"precio_venta":99.99,"cod_prod":"SKU001","post_id":123}]'

# Tipo de cambio (Solu Currencies Exchange)
curl -X POST "$API/option/up-tipo-cambio-web-v2?token=$TOKEN" \
  -H 'Content-Type: application/json' \
  -d '{"tipo_cambio":"3.85","currency_code":"PEN"}'
```

Todas las rutas, con sus respuestas, en [DOC_API_COLLECTION.md](DOC_API_COLLECTION.md).

## 6. Leer las respuestas

En las rutas que reciben listas, el código es 200 aunque falle algún producto. **Revisa `error` en cada elemento:**

```json
{
  "status": "ok",
  "result": [
    {"rowAffect": 1, "post_id": 123, "cod_prod": "SKU001", "error": false, "msg_error": ""},
    {"rowAffect": 0, "post_id": 124, "cod_prod": "SKU002", "error": true, "msg_error": "stock_act debe ser un numero"}
  ]
}
```

| Código | Significado |
|---|---|
| 200 | Procesada. Con cuerpo vacío: método HTTP incorrecto |
| 400 | Datos incorrectos |
| 401 | Credenciales o token no válidos |
| 403 | IP en la lista negra |
| 404 | Ruta inexistente o excepción interna |
| 429 | IP bloqueada por intentos fallidos |
| 500 | Error del servidor o de configuración |

## 7. Ver los logs

```bash
tail -f Logs/access_log.log Logs/response_log.log

# Errores
tail -n 20 Logs/error.log

# Buscar una petición por su X-Request-ID
grep -h "req_6907a5a036eb75.23645529" Logs/*.log
```

Los logs contienen contraseñas y tokens: no los compartas sin revisarlos.

---

## Ejemplos en otros lenguajes

### JavaScript (fetch)

```javascript
const API = 'https://tu-dominio.com/api_rest_sync';

const login = await fetch(`${API}/user/login`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify({ user: process.env.API_USER, password: process.env.API_PASSWORD })
});
if (!login.ok) throw new Error(`Login fallido: ${login.status}`);
const { token } = await login.json();

const res = await fetch(`${API}/product/up-product-stock?token=${token}`, {
  method: 'POST',
  headers: { 'Content-Type': 'application/json' },
  body: JSON.stringify([{ stock_act: 50, cod_prod: 'SKU001', post_id: 123 }])
});
const { result } = await res.json();
result.filter(p => p.error).forEach(p => console.error(p.post_id, p.msg_error));
```

### Python (requests)

```python
import os
import requests

API = 'https://tu-dominio.com/api_rest_sync'

login = requests.post(f'{API}/user/login', json={
    'user': os.environ['API_USER'],
    'password': os.environ['API_PASSWORD'],
})
login.raise_for_status()
token = login.json()['token']

res = requests.post(
    f'{API}/product/up-product-stock',
    params={'token': token},
    json=[{'stock_act': 50, 'cod_prod': 'SKU001', 'post_id': 123}],
)
res.raise_for_status()
for p in res.json()['result']:
    if p['error']:
        print(p['post_id'], p['msg_error'])
```

### PHP (cURL)

```php
function api(string $url, array $datos): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($datos),
        CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
        CURLOPT_RETURNTRANSFER => true,
    ]);
    return json_decode((string)curl_exec($ch), true) ?? [];
}

$api = 'https://tu-dominio.com/api_rest_sync';
$login = api("$api/user/login", ['user' => getenv('API_USER'), 'password' => getenv('API_PASSWORD')]);
if (empty($login['token'])) {
    exit('Login fallido: ' . ($login['error_msg'] ?? 'sin respuesta'));
}

$res = api("$api/product/up-product-stock?token={$login['token']}", [
    ['stock_act' => 50, 'cod_prod' => 'SKU001', 'post_id' => 123],
]);
```

**Reutiliza el token.** Dura 24 horas: no hace falta un login antes de cada operación.
