# Pasar api_rest_sync a producción

## Resumen rápido

En el servidor, después de subir los cambios:

```bash
cd /home/adcomputers.com.pe/public_html/api_rest_sync \
  && composer install --no-dev --optimize-autoloader --no-interaction \
  && find Logs -type f \( -name '*.log' -o -name '*.log.*' \) -delete \
  && echo "Listo para producción"
```

Hace tres cosas, y se detiene si alguna falla:

1. Entra en la carpeta de la API. Comprueba que esa sea tu ruta.
2. Quita PHPUnit y lo demás de desarrollo, y optimiza `vendor`.
3. Borra los logs. Conserva la carpeta `Logs` y su `README.md`.

> **Los logs borrados no se pueden recuperar.** Si necesitas alguno, cópialo antes
> a una carpeta que no sea pública. `access_log` contiene contraseñas.

---

## 1. En tu equipo (local)

### Paquetes de PHP (una sola vez)

```shell
sudo apt update
sudo add-apt-repository -y universe
sudo apt install -y php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl \
  php8.3-zip php8.3-intl php8.3-sqlite3 php8.3-mysql php8.3-xdebug php-pcov unzip git
php -v                 # debe decir PHP 8.3.x
php -m | grep -i pcov  # debe aparecer "pcov"
```

### Dependencias de desarrollo

`vendor` se instala fuera del proyecto:

```shell
cd www/html/public_html/api_rest_sync
export COMPOSER_VENDOR_DIR=~/.vendors/api_rest_sync
composer install
```

Solo si PHPUnit todavía no está en `composer.json`:

```shell
composer require --dev phpunit/phpunit:^9.6
```

### Dependencias de la web local

La web busca `vendor/` dentro del proyecto. Sin esa carpeta responde 500 con el cuerpo vacío:

```shell
COMPOSER_VENDOR_DIR=vendor composer install --no-dev --optimize-autoloader
```

Repite este comando cuando cambien las dependencias de la web.

| Carpeta | Para qué |
|---|---|
| `api_rest_sync/vendor` | La web, sin PHPUnit |
| `~/.vendors/api_rest_sync` | Pruebas y desarrollo |

### Ejecutar las pruebas antes de subir

```shell
# Pruebas
XDEBUG_MODE=coverage composer test

# Cobertura
XDEBUG_MODE=coverage composer test-coverage

# La que usa CI.yml para SonarQube
XDEBUG_MODE=coverage $COMPOSER_VENDOR_DIR/bin/phpunit --coverage-clover=coverage/clover.xml --testdox
```

`composer test` y `composer test-coverage` necesitan esto en `composer.json`:

```json
"scripts": {
  "test": "phpunit",
  "test-coverage": "phpunit --coverage-clover=coverage/clover.xml"
}
```

Preparación de la base de datos de pruebas en [DOC_TEST.md](DOC_TEST.md).

## 2. Qué subir

**Sí:** el código, `.htaccess`, `composer.json` y `composer.lock`.

**No:**

- `vendor/` (se genera en el servidor)
- `Logs/*.log`
- `Tests/`, `coverage/`, `phpunit.xml`, `.env.testing` y `.env.testing.example`
- `auth.sql`, `migracion.sql`, `generate_user.php` y `test.php`
- `.env.development` y `.env.example`
- Los `.md`, incluido este: muestran rutas y detalles internos

## 3. En el servidor

1. Haz una copia de seguridad de la base de datos y de la carpeta.
2. Solo la primera vez que subas los cambios de diciembre de 2026, ejecuta en la
   base de datos `migracion.sql` (o `auth.sql` si no existe la tabla de usuarios).
   Hazlo justo antes de subir los archivos: el login falla hasta completar los dos pasos.
3. Sube los archivos.
4. Comprueba que `index.php` carga el `.env` de producción:

   ```php
   //$dotenv = Dotenv\Dotenv::createImmutable(__DIR__, '.env.development');
   $dotenv = Dotenv\Dotenv::createImmutable(__DIR__, '.env.production');
   ```

5. Comprueba que `.env.production` tiene una `SECRET_KEY` propia, distinta de la local.
   Sin ella, la API responde 500.
6. Si la web usa Cloudflare, comprueba que `.env.production` tiene `TRUSTED_PROXIES`
   con sus rangos. Ver [DOC_README.md](DOC_README.md#cloudflare-y-trusted_proxies).
7. Ejecuta el comando del resumen.

## 4. Comprobar que todo quedó bien

```bash
# Debe decir "OK: sin PHPUnit"
test -d vendor/phpunit && echo "ERROR: PHPUnit sigue instalado" || echo "OK: sin PHPUnit"

# Tamaño de cada carpeta
du -sh vendor Logs

# Debe responder {"status":"ok",...}
curl https://TU-DOMINIO/api_rest_sync/health-check
```

Haz también un login desde Postman: `health-check` no comprueba la base de datos.

Si responde 500 con el cuerpo vacío, falta `vendor` o hay un espacio sin comillas en
el `.env`. Más casos en [DOC_README.md](DOC_README.md#solución-de-problemas).

Después de ese login, mira qué IP registró. Debe ser tu IP pública, no una de Cloudflare:

```bash
tail -n 1 Logs/auth.log
```

Comprueba también que el sincronizador inicia sesión. Si cambiaste la contraseña,
cámbiala en él a la vez: cada IP se bloquea 24 horas tras 5 fallos.

---

## Casos especiales

### El servidor no tiene Composer

1. En tu equipo: `COMPOSER_VENDOR_DIR=vendor composer install --no-dev --optimize-autoloader`
2. Sube la carpeta `api_rest_sync/vendor` completa y reemplaza la del servidor.

Tu carpeta de desarrollo (`~/.vendors`) no cambia.

### Proteger los archivos que no son de la web

El `.htaccess` actual permite descargar los `.md` y `.sql` que estén en la carpeta.
Lo principal es no subirlos. Como segunda protección, añade esto al `.htaccess`,
después del bloque "Protect sensitive files":

```apache
<FilesMatch "\.(md|sql|sh|bpm|xml|log)$">
    <IfModule mod_authz_core.c>
        Require all denied
    </IfModule>
    <IfModule !mod_authz_core.c>
        Order deny,allow
        Deny from all
    </IfModule>
</FilesMatch>
```

Compruébalo; debe responder 403 o 404, nunca 200:

```bash
curl -s -o /dev/null -w '%{http_code}\n' https://TU-DOMINIO/api_rest_sync/DOC_README.md
```

### Rehacer vendor desde cero

Normalmente **no hace falta**: `composer install --no-dev` ya quita lo que sobra.
Úsalo solo si `vendor` está dañado. La API no funcionará hasta que termine.

```bash
cd /home/adcomputers.com.pe/public_html/api_rest_sync \
  && rm -rf vendor \
  && composer install --no-dev --optimize-autoloader --no-interaction
```

### Borrar solo los logs

```bash
cd /home/adcomputers.com.pe/public_html/api_rest_sync \
  && find Logs -type f \( -name '*.log' -o -name '*.log.*' \) -delete
```

Para ver antes qué se borraría, ejecuta lo mismo sin `-delete`.

### No hagas esto en producción

- `composer update`: puede instalar versiones que no has probado.
- `composer install` sin `--no-dev`: instala PHPUnit.
