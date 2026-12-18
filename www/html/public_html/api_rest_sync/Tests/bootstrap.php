<?php

/**
 * Arranque de las pruebas. Nunca lee .env.development ni .env.production:
 * solo .env.testing, y solo los datos de la base de datos de pruebas.
 */

$root = dirname(__DIR__);
//$loader = require $root . '/vendor/autoload.php';
// Orden: COMPOSER_VENDOR_DIR (local, fuera de /mnt/e) → vendor/ (CI)
// =========== > Start vendorAutoload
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
//require_once $autoload;
$loader = require $autoload;       // ahora
// =========== > End vendorAutoload

$loader->addPsr4('Tests\\', __DIR__);

$env = is_file($root . '/.env.testing')
    ? Dotenv\Dotenv::parse((string)file_get_contents($root . '/.env.testing'))
    : [];

// Valores fijos, para que el resultado no dependa de la configuracion de cada equipo
$_ENV = [
    'DB_HOST'               => $env['DB_HOST'] ?? '',
    'DB_PORT'               => $env['DB_PORT'] ?? '3306',
    'DB_NAME'               => $env['DB_NAME'] ?? '',
    'DB_USERNAME'           => $env['DB_USERNAME'] ?? '',
    'DB_PASSWORD'           => $env['DB_PASSWORD'] ?? '',
    'DB_PREFIX'             => 'wp_',
    'SECRET_KEY'            => 'clave-solo-para-pruebas-0123456789abcdef',
    'LOGIN_CLEANUP_PERCENT' => '0', // sin limpieza aleatoria durante las pruebas
    'LOG_PATH'              => sys_get_temp_dir() . '/api_rest_sync_tests_' . getmypid(),
];
$_SERVER['REQUEST_ID'] = 'req_test';

require_once $root . '/Config/Config.php';
