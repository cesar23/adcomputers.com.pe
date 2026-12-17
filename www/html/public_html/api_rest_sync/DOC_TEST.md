# Pruebas con PHPUnit en api_rest_sync

## Uso diario

Con todo preparado, desde la carpeta `api_rest_sync`:

```bash
# Todas las pruebas
$COMPOSER_VENDOR_DIR/bin/phpunit --testdox

# Solo las que no necesitan base de datos
$COMPOSER_VENDOR_DIR/bin/phpunit --testsuite unit

# Todas, con informe de cobertura en coverage/clover.xml
XDEBUG_MODE=coverage $COMPOSER_VENDOR_DIR/bin/phpunit --coverage-clover=coverage/clover.xml --testdox
```

Resultado esperado: `OK (46 tests, 159 assertions)`

| Grupo | Pruebas | Base de datos |
|---|---|---|
| `unit` | 29 | No |
| `integration` | 17 | Sí, `adcomputer_web_test` |

> **Las pruebas de integración borran datos.** En cada ejecución vacían las tablas
> de usuarios, intentos de login, bloqueos, `wp_posts`, `wp_postmeta`, `wp_options`
> y `wp_wc_product_meta_lookup` de la base de datos de pruebas.
> Por eso se niegan a funcionar si `DB_NAME` no termina en `_test`.
> No quites esa comprobación.

---

# Preparación (una sola vez)

## 1. Instalar PHPUnit

`vendor` está fuera del proyecto, en la carpeta que indica `COMPOSER_VENDOR_DIR`:

```bash
echo $COMPOSER_VENDOR_DIR     # debe mostrar /home/cesar/.vendors/api_rest_sync
composer install
```

Si la variable sale vacía:

```bash
export COMPOSER_VENDOR_DIR=/home/cesar/.vendors/api_rest_sync
```

Para no tener que escribirla en cada terminal, añade esa línea a tu `~/.zshrc` o `~/.bashrc`.

Si PHPUnit todavía no está en `composer.json`:

```bash
composer require --dev phpunit/phpunit:^9.6
```

Esta carpeta es solo para desarrollo. La web usa otra copia, dentro del proyecto:
ver [DOC_DEPLOY.md](DOC_DEPLOY.md#dependencias-de-la-web-local).

## 2. Crear la base de datos y el usuario

Entra en MariaDB como root:

```bash
docker exec -it adcomputer-mariadb mariadb -u root -p
```

Ejecuta esto con una contraseña tuya:

```sql
CREATE DATABASE adcomputer_web_test CHARACTER SET utf8mb4;
CREATE USER 'api_test'@'%' IDENTIFIED BY 'TU_CLAVE_DE_PRUEBAS';
GRANT ALL PRIVILEGES ON adcomputer_web_test.* TO 'api_test'@'%';
EXIT;
```

`api_test` solo tiene acceso a la base de datos de pruebas: aunque algo estuviera
mal configurado, no podría tocar `adcomputer_web`.

## 3. Copiar las tablas de adcomputer_web

Copia **solo la estructura, sin los datos**. Así las pruebas usan las tablas reales
de WordPress y no se duplican los datos de tus clientes.

Entra en el contenedor:

```bash
docker exec -it adcomputer-mariadb bash
```

Dentro del contenedor:

```bash
# 1. Exportar la estructura. Solo lee adcomputer_web, no la modifica
mariadb-dump -u root -p --no-data --skip-triggers --skip-add-drop-table adcomputer_web > /tmp/estructura.sql

# 2. Importarla. Comprueba que el nombre termina en _test
mariadb -u root -p adcomputer_web_test < /tmp/estructura.sql

# 3. Limpiar y salir
rm /tmp/estructura.sql
exit
```

`--skip-add-drop-table` es una protección: si importaras por error en una base de
datos que ya tiene tablas, daría `already exists` en lugar de borrarlas.

**Este paso es opcional.** Si dejas la base de datos vacía, las pruebas crean
versiones sencillas de las tablas que necesitan.

## 4. Configurar .env.testing

```bash
cp .env.testing.example .env.testing
```

Contenido:

```
DB_HOST=127.0.0.1
DB_PORT=3306
DB_NAME=adcomputer_web_test
DB_USERNAME=api_test
DB_PASSWORD=TU_CLAVE_DE_PRUEBAS
```

- **`DB_HOST` es `127.0.0.1`**, porque PHPUnit se ejecuta en WSL. El nombre
  `adcomputer-mariadb` solo funciona dentro de Docker, y por eso se usa en
  `.env.development`.
- Para ver qué puerto publica el contenedor: `docker port adcomputer-mariadb 3306`

## 5. Añadir al .gitignore

```
.env.testing
/coverage/
```

## 6. Comprobar

```bash
$COMPOSER_VENDOR_DIR/bin/phpunit --testdox
```

---

# Empezar de nuevo con la base de datos de pruebas

Útil si cambió la estructura de `adcomputer_web` o si copiaste también los datos.

Entra como root (paso 2) y **lee bien el nombre antes de pulsar Enter**:

```sql
DROP DATABASE adcomputer_web_test;
CREATE DATABASE adcomputer_web_test CHARACTER SET utf8mb4;
EXIT;
```

Después repite el paso 3. El usuario y sus permisos se conservan.

Para cambiar la contraseña del usuario de pruebas:

```sql
ALTER USER 'api_test'@'%' IDENTIFIED BY 'NUEVA_CLAVE';
```

---

# Errores frecuentes

| Mensaje | Solución |
|---|---|
| `debe terminar en _test` | `.env.testing` apunta a otra base de datos. Corrige `DB_NAME` |
| `getaddrinfo for adcomputer-mariadb failed` | Usa `DB_HOST=127.0.0.1` |
| `Connection refused` | El contenedor está parado o el puerto es otro. Revisa `docker ps` |
| `Access denied for user` | La clave no coincide o falta el `GRANT` del paso 2 |
| `Unknown database` | Falta crear la base de datos (paso 2) |
| `Column count doesn't match value count` | Tienes versiones antiguas de los archivos de `Tests/Integration` |
| `No filter is configured` | Falta el bloque `<coverage>` en `phpunit.xml` |
| `addPsr4() on null` | En `Tests/bootstrap.php` debe decir `$loader = require $autoload;` |
| `No se encontró autoload.php` | Ejecuta `composer install` y revisa `COMPOSER_VENDOR_DIR` |
| Las 17 de integración salen como omitidas | No existe `.env.testing` o `DB_NAME` está vacío |
| Las pruebas pasan, pero la web responde 500 vacío | Falta `vendor/` dentro de `api_rest_sync`. Ver [DOC_DEPLOY.md](DOC_DEPLOY.md#dependencias-de-la-web-local) |

---

# Qué no cubren las pruebas

Las rutas completas por HTTP, `CacheController`, el tipo de cambio y las librerías
`Wp*.php`. Después de un cambio importante, prueba también esas rutas desde Postman.

---

# No subir a producción

`Tests/`, `phpunit.xml`, `DOC_TEST.md`, `.env.testing`, `.env.testing.example` y `coverage/`.
