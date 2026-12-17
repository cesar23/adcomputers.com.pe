<?php
date_default_timezone_set('America/Lima');
header('X-Powered-By: Our company\'s development team');
if (function_exists('header_remove')) {
    header_remove('X-Powered-By'); // PHP 5.3+
} else {
    @ini_set('expose_php', 'off');

}

// ------------------------------------------------------------------
// Constantes que dependen del .env (index.php lo carga antes que este archivo)
// Nombres de tablas: Config/Tables.php    Valores fijos: Config/App.php
// ------------------------------------------------------------------

// Rutas
define('SYSTEM_PATH', dirname(__DIR__) . DIRECTORY_SEPARATOR);
defined('BASEPATH') || define('BASEPATH', $_ENV['APP_BASEPATH'] ?? '/api_rest_sync/');

// Base de datos: prefijo de las tablas de WordPress
define('__DB_PREFIX__', $_ENV['DB_PREFIX'] ?? 'wp_');

// Autenticacion. SECRET_KEY no tiene valor por defecto: index.php se detiene si falta.
define('__AUTH__', 'token');
define('__SECRET_KEY__', $_ENV['SECRET_KEY'] ?? '');
define('__EXPIRE_TOKEN__', $_ENV['EXPIRE_TOKEN'] ?? 'PT1H'); // 1 hora (formato DateInterval)
define('__EXPIRE_TOKEN_JWT__', (int)($_ENV['EXPIRE_TOKEN_JWT'] ?? 24)); // horas
define('__JWT_ISSUER__', $_ENV['JWT_ISSUER'] ?? 'api_rest_sync');
define('__JWT_AUDIENCE__', $_ENV['JWT_AUDIENCE'] ?? 'api_rest_sync_clients');
