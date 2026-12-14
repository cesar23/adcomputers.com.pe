<?php

/**
 * Bootstrap PHPUnit — Solu Admin Utils
 *
 * REGLA DE ORO: plugin_dir_path() se llama en scope global del plugin
 * (línea 26 de solu-admin-utils.php), por tanto debe existir como función
 * PHP real ANTES de cualquier require_once. Brain\Monkey NO puede
 * interceptar llamadas que ocurren durante la carga del archivo.
 *
 * Orden obligatorio:
 *   1. Funciones WP globales (php nativo, no Brain\Monkey)
 *   2. vendor/autoload.php
 *   3. $wpdb stub
 *   4. Constantes WP
 *   5. stub solu_log
 *   6. require_once del plugin principal
 */


if (!function_exists('add_shortcode')) { function add_shortcode($tag, $cb) {} }

// ============================================================
// 1. FUNCIONES WP — deben existir antes de cargar el plugin
// ============================================================
if (!function_exists('plugin_dir_path')) {
  function plugin_dir_path(string $file): string {
    return dirname($file) . DIRECTORY_SEPARATOR;
  }
}
if (!function_exists('plugin_dir_url')) {
  function plugin_dir_url(string $file): string {
    return 'http://localhost/wp-content/plugins/' . basename(dirname($file)) . '/';
  }
}
if (!function_exists('add_action')) {
  function add_action(): bool { return true; }
}
if (!function_exists('add_filter')) {
  function add_filter(): bool { return true; }
}

if (!function_exists('apply_filters')) {
  function apply_filters(string $tag, mixed $value): mixed { return $value; }
}
if (!function_exists('register_activation_hook')) {
  function register_activation_hook(): bool { return true; }
}
if (!function_exists('register_deactivation_hook')) {
  function register_deactivation_hook(): bool { return true; }
}
if (!function_exists('update_option')) {
  function update_option(string $key, mixed $value): bool { return true; }
}
if (!function_exists('delete_option')) {
  function delete_option(string $key): bool { return true; }
}
if (!function_exists('get_option')) {
  function get_option(string $key, mixed $default = false): mixed { return $default; }
}
if (!function_exists('is_admin')) {
  function is_admin(): bool { return false; }
}

if (!function_exists('__')) {
  function __(string $text, string $domain = 'default'): string { return $text; }
}
if (!function_exists('esc_html__')) {
  function esc_html__(string $text, string $domain = 'default'): string { return $text; }
}
if (!function_exists('esc_html')) {
  function esc_html(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
}
if (!function_exists('esc_attr')) {
  function esc_attr(string $text): string { return htmlspecialchars($text, ENT_QUOTES); }
}
if (!function_exists('esc_url')) {
  function esc_url(string $url): string { return $url; }
}
if (!function_exists('wp_kses_post')) {
  function wp_kses_post(string $text): string { return $text; }
}
if (!function_exists('admin_url')) {
  function admin_url(string $path = ''): string {
    return 'http://localhost/wp-admin/' . ltrim($path, '/');
  }
}
if (!function_exists('get_bloginfo')) {
  function get_bloginfo(string $show = ''): string { return '6.5'; }
}
if (!function_exists('solu_log')) {
  function solu_log(mixed $message, string $level = 'info'): void {}
}

// ============================================================
// 2. Autoloader de Composer
// ============================================================
// Orden: COMPOSER_VENDOR_DIR (local, fuera de /mnt/e) → vendor/ (CI)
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
// 3. $wpdb global (el plugin usa $wpdb->prefix en scope global)
// ============================================================
global $wpdb;
$wpdb = new class {
  public string $prefix = 'wp_';
};

// ============================================================
// 4. Constantes WP
// ============================================================
if (!defined('ABSPATH')) {
  define('ABSPATH', dirname(__DIR__, 2) . DIRECTORY_SEPARATOR);
}
if (!defined('WPINC')) {
  define('WPINC', 'wp-includes');
}

// ============================================================
// 5. Cargar el plugin principal
//    plugin_dir_path() ya existe → no fallará
// ============================================================
require_once dirname(__DIR__, 2) . '/solu-admin-utils.php';