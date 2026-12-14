# PHPUnit + coverage para solu-admin-utils

Probado con PHP 8.3.6 + PCOV 1.0.11 en Ubuntu 24.04, PHPUnit 12.5 y Brain Monkey 2.8:
37 pruebas, 100 aserciones, 1 incompleta (bug real en generateSlug).

## 1. Preparar Ubuntu (una sola vez)
```bash
sudo apt update
sudo apt install -y php8.3-cli php8.3-mbstring php8.3-xml php8.3-curl php8.3-zip php8.3-intl php-pcov unzip git composer
php -v && php -m | grep -i pcov
```

## 2. Copiar los archivos al plugin
Descomprime `phpunit-solu-admin-utils.zip` dentro de
`www/html/public_html/wp-content/plugins/solu-admin-utils/` para que quede:
```
solu-admin-utils/
  composer.json  composer.lock  phpunit.xml.dist
  tests/bootstrap.php
  tests/Unit/*.php
```

## 3. Instalar dependencias y ejecutar
```bash
cd /mnt/e/projects_webs_resources/adcomputers.com.pe/www/html/public_html/wp-content/plugins/solu-admin-utils
composer install
composer test             # solo pruebas, rápido
composer test:coverage    # pruebas + coverage (terminal, coverage/html y coverage/clover.xml)
```
Abre `coverage/html/index.html` en el navegador para ver línea por línea.
`coverage/clover.xml` es la ruta que tu sonar-project.properties ya espera.

## Cómo funciona
- No carga WordPress: `tests/bootstrap.php` define ABSPATH en una carpeta temporal
  y las constantes del plugin, y carga los utils.
- Las funciones de WordPress (update_option, add_action, esc_html...) se simulan con
  Brain Monkey en cada prueba (ver `tests/Unit/TestCase.php` y `AdminNoticesTest.php`).
- `vendor/`, `coverage/` y `.phpunit.cache` ya están en tu .gitignore.
- No subas `vendor/`, `tests/` ni `composer.*` al hosting.

## Hallazgos
1. `StringUtils::generateSlug('Árbol Ñandú')` devuelve `rbol-andu`: `strtolower` no
   convierte mayúsculas con tilde. Arreglo: usar `mb_strtolower($string, 'UTF-8')`.
   Cuando lo corrijas, la prueba incompleta pasará sola.
2. solu-admin-utils y solu-currencies-exchange-rate definen las mismas funciones
   (`solu_format_currency`, `solu_decrease_amount_by_percentage`...) con
   `function_exists`. WordPress carga primero solu-admin-utils (orden alfabético), así que
   las validaciones de la versión de currencies (no negativos, 0–100 %) nunca se ejecutan.
3. `solu_log()` escribe `solu_log.log` en la raíz pública del sitio (ABSPATH): cualquiera
   puede descargarlo por URL. Mejor `wp-content/uploads/solu-logs/` con un .htaccess que lo
   bloquee, o fuera de public_html.

## Coverage actual
| Archivo | Líneas cubiertas |
|---|---|
| includes/functions.php | 11/11 |
| utils/AdminNotices.php | 36/37 |
| utils/StringUtils.php | 52/55 |
| utils/DateUtils.php | 84/89 |
| utils/LogUtils.php | 34/37 |
| includes/admin/* y config/global_vars.php | 0 (siguiente paso) |
| **Total** | **47.5 % de líneas, 85 % de métodos** |
