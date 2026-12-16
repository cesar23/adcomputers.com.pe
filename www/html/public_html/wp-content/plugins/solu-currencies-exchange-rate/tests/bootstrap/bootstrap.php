<?php

/**
 * Bootstrap PHPUnit — Solu Currencies Exchange
 *
 * A diferencia de solu-admin-utils, aquí NO se definen funciones de WordPress
 * con PHP real: Brain Monkey las simula en cada prueba (Functions\when/expect).
 * Para que eso funcione, el autoload de Composer (que trae Patchwork) se carga
 * PRIMERO y luego los archivos del plugin.
 *
 * No se carga solu-currencies-exchange-rate.php (necesita WordPress completo y
 * WooCommerce); se cargan los archivos con la lógica que sí se puede probar.
 */

// ============================================================
// 1. Autoloader de Composer
//    Orden: COMPOSER_VENDOR_DIR (local, fuera de /mnt/e) → vendor/ (CI)
// ============================================================
$candidatos = array_filter([
  getenv('COMPOSER_VENDOR_DIR') ?: null,
  dirname(__DIR__, 2) . '/vendor',
]);
$autoload = null;
foreach ($candidatos as $dir) {
  if (file_exists($dir . '/autoload.php')) {
    $autoload = $dir . '/autoload.php';
    break;
  }
}
if ($autoload === null) {
  fwrite(STDERR, "No se encontró autoload.php. Ejecuta primero: composer install\n");
  exit(1);
}
require_once $autoload;

// ============================================================
// 2. Entorno falso de WordPress en una carpeta temporal
//    (los logs y los JSON nunca tocan el sitio real)
// ============================================================
$soluTmp = sys_get_temp_dir() . '/solu-currencies-tests-' . getmypid();
@mkdir($soluTmp . '/wp-admin/includes', 0777, true);
@mkdir($soluTmp . '/wp-content', 0777, true);
// create_tables() hace require_once de este archivo
file_put_contents($soluTmp . '/wp-admin/includes/upgrade.php', "<?php\n");
register_shutdown_function(static function () use ($soluTmp) {
  exec('rm -rf ' . escapeshellarg($soluTmp));
});

define('ABSPATH', $soluTmp . '/');
define('WP_CONTENT_DIR', $soluTmp . '/wp-content');
if (!defined('ARRAY_A')) {
  define('ARRAY_A', 'ARRAY_A');
}

// ============================================================
// 3. Constantes del plugin (copiadas de solu-currencies-exchange-rate.php)
// ============================================================
define('SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN', 'solu_currencies_exchange');
define('SOLU_CURRENCIES_EXCHANGE_VERSION', '2.3.0');
define('SOLU_CURRENCIES_EXCHANGE_PATH', dirname(__DIR__, 2) . '/');
define('SOLU_CURRENCIES_EXCHANGE_URL', 'http://localhost/wp-content/plugins/solu-currencies-exchange-rate/');
define('SOLU_CURRENCIES_EXCHANGE_TABLE', 'wp_' . SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN);
define('SOLU_CURRENCIES_EXCHANGE_TABLE_LOG', 'wp_' . SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN . '_log');
define('SOLU_CURRENCIES_EXCHANGE_OPTION_VERSION_PLUGIN', SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN . '_version');
define('SOLU_CURRENCIES_EXCHANGE_OPTION_SHORTEN_TITLE', SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN . '_shorten_title');
define('SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON', WP_CONTENT_DIR . '/uploads/solu-currencies-storage/currencies.json');
define('SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON', WP_CONTENT_DIR . '/uploads/solu-currencies-storage/currency_alternative.json');

// ============================================================
// 4. Archivos del plugin bajo prueba
// ============================================================
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/utils/DateUtils.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/utils/PriceUtils.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/utils/LogUtils.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/functions.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/storage_functions.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/theme_functions.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/front_filters.php';
