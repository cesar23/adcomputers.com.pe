# Pruebas de solu-currencies-exchange-rate (PHPUnit 11 + PHP 8.3)

Verificado con PHP 8.3.6, PHPUnit 11.5.58, Brain Monkey 2.8 y PCOV:
**48 pruebas, 90 aserciones, 1 incompleta a propósito (marca un bug real).**

Mismo estándar que solu-admin-utils: `composer.json` sin `vendor-dir`. En tu PC, `vendor/` va
fuera de /mnt/e con la variable `COMPOSER_VENDOR_DIR`; en el CI se usa `vendor/` normal.
El bootstrap busca `autoload.php` en: COMPOSER_VENDOR_DIR → vendor/.

## Pasos
```bash
cd /mnt/e/projects_webs_resources/adcomputers.com.pe/www/html/public_html/wp-content/plugins

# 1. Descomprimir encima de la carpeta plugins/ (solo archivos de pruebas, no toca el código)
unzip -o /ruta/solu-currencies-tests-v2.zip -d .
cd solu-currencies-exchange-rate

# 2. Limpiar restos anteriores
rm -rf vendor .phpunit.cache

# 3. vendor/ fuera de /mnt/e (evita "File name too long")
export COMPOSER_VENDOR_DIR=~/.vendors/solu-currencies-exchange-rate

# 4. Instalar y ejecutar
composer install
composer test            # rápido
composer test-coverage   # coverage/clover.xml + coverage/html/index.html
```

### Opcional: no repetir el export (direnv)
```bash
sudo apt install -y direnv
echo 'eval "$(direnv hook bash)"' >> ~/.bashrc   # o zsh: direnv hook zsh >> ~/.zshrc
echo 'export COMPOSER_VENDOR_DIR=~/.vendors/solu-currencies-exchange-rate' > .envrc
direnv allow
```
Al entrar en la carpeta la variable se carga sola. `.envrc` ya está en `.gitignore`.

### En el CI (GitHub Actions)
No definas `COMPOSER_VENDOR_DIR`: `composer install` crea `vendor/` y el bootstrap lo encuentra.

## Qué se prueba
| Archivo de prueba | Qué cubre |
|---|---|
| PriceUtilsTest | formato de moneda, `solu_parse_formatted_number` (1,234.56 / 1.234,56 / 12,5...), % con validaciones |
| DateUtilsTest | formato, validación, diferencias, `solu_validate_currency_fields` |
| LogUtilsTest | `solu_log` (en carpeta temporal, nunca en el sitio) |
| EntitiesTest | `SoluCurrenciesExchange`, `SoluCurrencyAlternative` |
| StorageFunctionsTest | JSON de monedas y moneda alternativa, `saveStorageTable` con `$wpdb` simulado |
| TablesValidationTest | tablas faltantes: aviso de error, botón para crearlas, precios sin romperse |
| FunctionsTest | activación/desactivación, opciones, `create_tables`, `delete_table`, galería, log en BD |
| ThemeFunctionsTest | `getAlternativeCurrencyPrice` (PEN divide, otras multiplican, tasa 0) y `renderTablePrice` (+5 % tarjeta) |

Diferencia con admin-utils: aquí el bootstrap NO define funciones de WordPress con PHP real;
Brain Monkey las simula en cada prueba (`Functions\when` / `Functions\expect`), así se puede
verificar qué opciones se guardan o borran. `$wpdb` se simula con Mockery (`fakeWpdb()`).

## Hallazgos
1. **Cache invertido en `getStorageTableAll()`** (storage_functions.php): si el JSON tiene
   menos de 2 h vuelve a consultar la BD, y si es más antiguo usa el JSON viejo. Además,
   si el archivo no existe intenta leerlo igual. Arreglo sugerido:
   ```php
   if (file_exists($json_file) && (time() - filemtime($json_file) < $hours)) {
       return json_decode(file_get_contents($json_file), true);
   }
   return saveStorageTable();
   ```
   Al corregirlo, la prueba incompleta pasará sola. Ojo: `saveStorageTable()` devuelve
   objetos y el JSON arrays; las funciones `getStorageTableJsonRow*` ya aceptan ambos.
2. **Funciones duplicadas con solu-admin-utils** (`solu_format_currency`,
   `solu_increase_amount_by_percentage`, `solu_decrease_amount_by_percentage`,
   `solu_convert_currency`, `solu_log`). WordPress carga primero solu-admin-utils, así que en
   el sitio real se usan las versiones de admin-utils, que **no validan** montos negativos
   ni porcentajes fuera de 0–100. Estas pruebas verifican la versión de currencies porque
   corren aisladas. Solución: renombrar con prefijo propio
   (p. ej. `solu_cer_...`) o mover las utilidades a un solo plugin.
3. Nombres de funciones globales muy genéricos (`set_options`, `create_tables`,
   `delete_table`, `save_log_db_table`): cualquier otro plugin con el mismo nombre rompe el
   sitio con "Cannot redeclare". Conviene prefijarlos.
4. ~~`solu_currencies_exchange_woocommerce_price_format()`: si no hay moneda alternativa
   guardada, `getStorageCurrencyAlternative()` devuelve `null` y se lee una propiedad de null.~~
   Corregido: si no hay moneda local/alternativa válida se devuelve el precio de WooCommerce.
5. **Tablas inexistentes**: el hook de activación solo corre al activar. Si la BD se importa
   sin `wp_solu_currencies_exchange` / `_log`, ahora el admin muestra un aviso de error con el
   botón "Crear tablas ahora" y el front no toca los precios (`TablesValidationTest`).

## Coverage
Total 27.5 % de líneas. Bien cubiertos: entidades 100 %, functions.php 54/58,
storage_functions.php 109/143, PriceUtils 29/34, DateUtils 23/29, LogUtils 15/16.
Pendiente: `solu_show_product_price_list/single` (necesitan simular `WC_Product`),
la parte admin y las plantillas.
