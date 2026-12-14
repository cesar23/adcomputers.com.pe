<?php
/**
 * WP-CLI Panel — panel de control oscuro de un solo archivo.
 *
 * USO:
 *  1. Sube este archivo a la carpeta de tu WordPress (o una carpeta hija).
 *  2. Ábrelo en el navegador: primero te mostrará un generador de hash.
 *     Copia el hash en PANEL_PASSWORD_HASH (abajo) y vuelve a subir el archivo.
 *  3. Inicia sesión, pulsa "Instalar WP-CLI" si no tienes wp-cli.phar.
 *  4. ¡¡BÓRRALO cuando termines!! Es una herramienta muy poderosa.
 *
 * Requisitos: PHP 7.2+ y proc_open habilitado (no estar en disable_functions).
 */

declare(strict_types=1);

// ====================== CONFIGURACIÓN ======================
const PANEL_PASSWORD_HASH = '$2y$10$OlEj3f6ZXSAJlvZqyf7XZ.yvjsSNgxKZgOJ4d8nQkfK/MT.28J09y';   // password_hash() de tu contraseña
const WP_PATH             = '';   // Ruta de WordPress. Vacío = autodetectar
const PHP_BIN_OVERRIDE    = '';   // Fuerza un binario PHP CLI. Vacío = autodetectar
const WPCLI_PHAR          = '';   // Ruta de wp-cli.phar. Vacío = autodetectar
const ALLOWED_IPS         = [];   // Ej: ['200.10.10.5']. Vacío = cualquiera
const ALLOW_DANGEROUS     = false;// true = permite eval, shell, --exec, --require en WP-CLI
const ALLOW_OS_SHELL      = true; // true = habilita el modo "OS Shell" para ejecutar comandos Linux nativos
const CMD_TIMEOUT         = 120;  // Segundos máximos por comando
const PHP_MEMORY          = '512M';
// ===========================================================

const PHAR_URL = 'https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar';

@ini_set('display_errors', '0');
header('X-Robots-Tag: noindex, nofollow');
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');

if (ALLOWED_IPS && !in_array($_SERVER['REMOTE_ADDR'] ?? '', ALLOWED_IPS, true)) {
  http_response_code(403);
  exit('Acceso denegado.');
}

session_name('wpclipanel');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => '/',
    'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'httponly' => true,
    'samesite' => 'Strict',
]);
session_start();
if (empty($_SESSION['csrf'])) {
  $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

// ---------------------- Utilidades ----------------------
function json_out(array $data, int $code = 200): void
{
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  exit;
}

function throttle_file(): string
{
  return sys_get_temp_dir() . '/wpclipanel_' . md5(($_SERVER['REMOTE_ADDR'] ?? '') . __FILE__) . '.json';
}
function throttle_state(): array
{
  $s = @json_decode((string)@file_get_contents(throttle_file()), true);
  if (!is_array($s) || time() - ($s['t'] ?? 0) > 900) {
    $s = ['n' => 0, 't' => time()];
  }
  return $s;
}
function throttle_fail(): void
{
  $s = throttle_state();
  $s['n']++;
  $s['t'] = time();
  @file_put_contents(throttle_file(), json_encode($s));
}

function home_dir(): string
{
  $h = getenv('HOME');
  if ($h && is_dir($h)) return $h;
  if (function_exists('posix_getpwuid') && function_exists('posix_geteuid')) {
    $u = @posix_getpwuid(posix_geteuid());
    if (!empty($u['dir']) && is_dir($u['dir'])) return $u['dir'];
  }
  return sys_get_temp_dir();
}

function clean_env(): array
{
  $env = [];
  foreach (getenv() as $k => $v) {
    if (!is_string($v)) continue;
    if (preg_match('/^(HTTP_|REQUEST_|SCRIPT_|QUERY_STRING|SERVER_|REMOTE_|GATEWAY_|CONTENT_|PATH_INFO|PATH_TRANSLATED|DOCUMENT_ROOT|PHP_SELF|PHPRC|PHP_INI_SCAN_DIR)/', $k)) continue;
    $env[$k] = $v;
  }
  $env['HOME'] = home_dir();
  $env['TERM'] = 'dumb';
  $env['WP_CLI_CACHE_DIR'] = sys_get_temp_dir() . '/wp-cli-cache';
  $env['WP_CLI_DISABLE_AUTO_CHECK_UPDATE'] = '1';
  if (empty($env['PATH'])) $env['PATH'] = '/usr/local/bin:/usr/bin:/bin';
  return $env;
}

/** Ejecuta un proceso SIN shell, con timeout. */
function run_proc(array $cmd, int $timeout, ?string $cwd = null): array
{
  if (!function_exists('proc_open')) {
    return ['code' => -1, 'out' => '', 'err' => 'proc_open está deshabilitado en este servidor (disable_functions).', 'timeout' => false];
  }
  $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
  $c = PHP_VERSION_ID >= 70400 ? $cmd : implode(' ', array_map('escapeshellarg', $cmd));
  $p = @proc_open($c, $spec, $pipes, $cwd, clean_env());
  if (!is_resource($p)) {
    return ['code' => -1, 'out' => '', 'err' => 'No se pudo iniciar el proceso.', 'timeout' => false];
  }
  fclose($pipes[0]);
  stream_set_blocking($pipes[1], false);
  stream_set_blocking($pipes[2], false);
  $out = $err = '';
  $start = microtime(true);
  $timedOut = false;
  $exit = null;
  $cap = 3 * 1024 * 1024;
  while (true) {
    $st = proc_get_status($p);
    if (!$st['running']) {
      $exit = $st['exitcode'];
      break;
    }
    if (microtime(true) - $start > $timeout) {
      proc_terminate($p, 9);
      $timedOut = true;
      break;
    }
    $r = [$pipes[1], $pipes[2]];
    $w = $e = null;
    if (@stream_select($r, $w, $e, 0, 200000) > 0) {
      foreach ($r as $s) {
        $d = fread($s, 65536);
        if ($d === false || $d === '') continue;
        if ($s === $pipes[1]) { if (strlen($out) < $cap) $out .= $d; }
        else { if (strlen($err) < $cap) $err .= $d; }
      }
    }
  }
  $out .= (string)stream_get_contents($pipes[1]);
  $err .= (string)stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $c2 = proc_close($p);
  return ['code' => $exit ?? $c2, 'out' => $out, 'err' => $err, 'timeout' => $timedOut];
}

// ---------------------- Detección de PHP (CLI) ----------------------
function find_php(): ?array
{
  if (!empty($_SESSION['php_bin'])) return $_SESSION['php_bin'];

  if (PHP_BIN_OVERRIDE !== '') {
    $cands = [PHP_BIN_OVERRIDE];
  } else {
    $cands = [
        '/opt/alt/php84/usr/bin/php',
        '/opt/alt/php83/usr/bin/php',
        '/opt/alt/php82/usr/bin/php',
        '/opt/alt/php81/usr/bin/php',
        '/opt/cpanel/ea-php83/root/usr/bin/php',
        '/opt/cpanel/ea-php82/root/usr/bin/php',
        '/opt/cpanel/ea-php81/root/usr/bin/php',
        '/usr/local/lsws/lsphp84/bin/php',
        '/usr/local/lsws/lsphp83/bin/php',
        '/usr/local/lsws/lsphp82/bin/php',
        '/usr/local/lsws/lsphp81/bin/php',
        '/usr/local/bin/php',
        '/usr/bin/php',
        'php',
    ];
    if (defined('PHP_BINDIR')) $cands[] = PHP_BINDIR . '/php';
    if (function_exists('shell_exec')) {
      $w = trim((string)@shell_exec('command -v php 2>/dev/null'));
      if ($w !== '') $cands[] = $w;
    }
  }

  foreach (array_unique($cands) as $p) {
    if ($p !== 'php' && !@is_executable($p)) continue;
    $r = run_proc([$p, '-r', 'echo PHP_SAPI,"|",PHP_VERSION;'], 10);
    if ($r['code'] === 0 && strpos($r['out'], 'cli|') === 0) {
      $info = ['bin' => $p, 'version' => substr($r['out'], 4)];
      $_SESSION['php_bin'] = $info;
      return $info;
    }
  }
  return null;
}

function find_phar(): ?string
{
  $c = [];
  if (WPCLI_PHAR !== '') $c[] = WPCLI_PHAR;
  $c[] = __DIR__ . '/wp-cli.phar';
  $c[] = dirname(__DIR__) . '/wp-cli.phar';
  $c[] = home_dir() . '/wp-cli.phar';
  $c[] = '/usr/local/bin/wp-cli.phar';
  foreach ($c as $f) {
    if (@is_file($f) && @is_readable($f)) return $f;
  }
  return null;
}

function find_wp_path(): string
{
  if (WP_PATH !== '') return WP_PATH;
  $dir = __DIR__;
  for ($i = 0; $i < 8; $i++) {
    if (is_file($dir . '/wp-load.php')) return $dir;
    $parent = dirname($dir);
    if ($parent === $dir) break;
    $dir = $parent;
  }
  $dir = __DIR__;
  for ($i = 0; $i < 8; $i++) {
    if (is_file($dir . '/wp-config.php')) return $dir;
    $parent = dirname($dir);
    if ($parent === $dir) break;
    $dir = $parent;
  }
  return __DIR__;
}

function resolve_wp_path(?string $custom): string
{
  if ($custom !== null && trim($custom) !== '') {
    $rp = realpath(trim($custom));
    if ($rp && is_dir($rp)) return $rp;
  }
  return find_wp_path();
}

/** Tokeniza una línea estilo shell (comillas, escapes) sin ejecutar nada. */
function parse_args(string $line): array
{
  $args = [];
  $cur = '';
  $in = false;
  $q = '';
  $len = strlen($line);
  for ($i = 0; $i < $len; $i++) {
    $ch = $line[$i];
    if ($q === '"' && $ch === '\\' && $i + 1 < $len && in_array($line[$i + 1], ['"', '\\', '$', '`'], true)) {
      $cur .= $line[++$i];
      continue;
    }
    if ($q !== '') {
      if ($ch === $q) { $q = ''; } else { $cur .= $ch; }
      continue;
    }
    if ($ch === '"' || $ch === "'") { $q = $ch; $in = true; continue; }
    if ($ch === '\\' && $i + 1 < $len) { $cur .= $line[++$i]; $in = true; continue; }
    if (ctype_space($ch)) {
      if ($in || $cur !== '') { $args[] = $cur; $cur = ''; $in = false; }
      continue;
    }
    $cur .= $ch;
    $in = true;
  }
  if ($in || $cur !== '') $args[] = $cur;
  return $args;
}

function validate_args(array $args): ?string
{
  if (!$args) return 'Comando vacío.';
  if (ALLOW_DANGEROUS) return null;
  $blockedCmd = ['shell', 'eval', 'eval-file'];
  if (in_array($args[0], $blockedCmd, true)) {
    return "El comando '{$args[0]}' está bloqueado. Cambia ALLOW_DANGEROUS a true para permitirlo.";
  }
  foreach ($args as $a) {
    if (preg_match('/^--(exec|require|ssh|http|path|config)(=|$)/', $a)) {
      return "El parámetro global '" . strtok($a, '=') . "' está bloqueado por seguridad.";
    }
  }
  return null;
}

function build_cmd(array $php, string $phar, string $wp, array $args, array $opt = []): array
{
  $cmd = [$php['bin'], '-d', 'memory_limit=' . PHP_MEMORY, '-d', 'display_errors=1', $phar, '--path=' . $wp, '--no-color'];
  if (function_exists('posix_geteuid') && @posix_geteuid() === 0) $cmd[] = '--allow-root';
  foreach ($args as $a) $cmd[] = $a;
  if (!empty($opt['skip_plugins'])) $cmd[] = '--skip-plugins';
  if (!empty($opt['skip_themes']))  $cmd[] = '--skip-themes';
  if (!empty($opt['yes']))          $cmd[] = '--yes';
  return $cmd;
}

function http_get(string $url): ?string
{
  if (function_exists('curl_init')) {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 15, CURLOPT_USERAGENT => 'wpcli-panel']);
    $d = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($d !== false && $code >= 200 && $code < 400) return $d;
  }
  $ctx = stream_context_create(['http' => ['timeout' => 15, 'header' => "User-Agent: wpcli-panel\r\n"]]);
  $d = @file_get_contents($url, false, $ctx);
  return $d === false ? null : $d;
}

// ---------------------- Autenticación ----------------------
function is_logged(): bool
{
  return !empty($_SESSION['auth']) && $_SESSION['auth'] === true;
}

if (isset($_GET['logout'])) {
  $_SESSION = [];
  session_destroy();
  header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
  exit;
}

// ---------------------- API ----------------------
if (isset($_GET['api'])) {
  if ($_SERVER['REQUEST_METHOD'] !== 'POST') json_out(['error' => 'Método no permitido'], 405);
  if (!is_logged()) json_out(['error' => 'Sesión expirada'], 401);
  $tok = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
  if (!hash_equals($_SESSION['csrf'], $tok)) json_out(['error' => 'Token CSRF inválido'], 403);

  $in = json_decode((string)file_get_contents('php://input'), true);
  if (!is_array($in)) $in = [];
  $action = (string)$_GET['api'];
  $php = find_php();
  $phar = find_phar();
  $wp = resolve_wp_path($in['path'] ?? null);

  switch ($action) {
    case 'info':
      $info = [
          'php'       => $php,
          'phar'      => $phar,
          'wp_path'   => $wp,
          'wp_found'  => is_file($wp . '/wp-load.php'),
          'wpcli'     => null,
          'wp'        => null,
          'user'      => function_exists('get_current_user') ? get_current_user() : '',
          'proc_open' => function_exists('proc_open'),
      ];
      if ($php && $phar) {
        $r = run_proc([$php['bin'], $phar, '--version', '--no-color'], 20);
        $info['wpcli'] = trim($r['out']);
        if ($info['wp_found']) {
          $cmd = build_cmd($php, $phar, $wp, ['core', 'version'], ['skip_plugins' => 1, 'skip_themes' => 1]);
          $r = run_proc($cmd, 30);
          $info['wp'] = $r['code'] === 0 ? trim($r['out']) : null;
        }
      }
      json_out($info);

    case 'install':
      $d = http_get(PHAR_URL);
      if (!$d || strlen($d) < 1000000) json_out(['ok' => false, 'error' => 'No se pudo descargar wp-cli.phar (revisa salida a internet / allow_url_fopen / cURL).']);
      $dest = __DIR__ . '/wp-cli.phar';
      if (@file_put_contents($dest, $d) === false) json_out(['ok' => false, 'error' => 'No se pudo escribir ' . $dest . ' (permisos).']);
      @chmod($dest, 0755);
      json_out(['ok' => true, 'path' => $dest]);

    case 'run':
      $mode = (string)($in['mode'] ?? 'wp');
      $line = trim((string)($in['cmd'] ?? ''));
      $t = microtime(true);

      if ($mode === 'shell') {
        if (!ALLOW_OS_SHELL) json_out(['error' => 'Modo OS Shell deshabilitado por seguridad (ALLOW_OS_SHELL = false).']);
        if ($line === '') json_out(['error' => 'Comando vacío.']);
        // Usamos sh -c para permitir pipes, redirecciones y alias nativos
        $cmd = ['/bin/sh', '-c', $line];
        $r = run_proc($cmd, CMD_TIMEOUT, is_dir($wp) ? $wp : __DIR__);
        $r['ms'] = (int)round((microtime(true) - $t) * 1000);
        json_out($r);
      }

      // Modo por defecto: WP-CLI
      if (!$php)  json_out(['error' => 'No se encontró un binario PHP CLI.']);
      if (!$phar) json_out(['error' => 'wp-cli.phar no encontrado. Pulsa "Instalar WP-CLI".']);
      $args = parse_args($line);
      if ($args && $args[0] === 'wp') array_shift($args);
      if ($err = validate_args($args)) json_out(['error' => $err]);
      $cmd = build_cmd($php, $phar, $wp, $args, [
          'skip_plugins' => !empty($in['skip_plugins']),
          'skip_themes'  => !empty($in['skip_themes']),
          'yes'          => !empty($in['yes']),
      ]);

      $r = run_proc($cmd, CMD_TIMEOUT, $wp);
      $r['ms'] = (int)round((microtime(true) - $t) * 1000);
      json_out($r);

    case 'phpinfo':
      $exts = get_loaded_extensions();
      sort($exts);
      json_out([
          'version'       => PHP_VERSION,
          'sapi'          => PHP_SAPI,
          'memory_limit'  => ini_get('memory_limit'),
          'max_execution' => ini_get('max_execution_time'),
          'upload_max'    => ini_get('upload_max_filesize'),
          'post_max'      => ini_get('post_max_size'),
          'disable_functions' => ini_get('disable_functions'),
          'extensions'    => $exts,
      ]);

    case 'diskusage':
      $target = is_dir($wp) ? $wp : __DIR__;
      $total = 0; $count = 0; $top = [];
      $it = new RecursiveIteratorIterator(
          new RecursiveDirectoryIterator($target, FilesystemIterator::SKIP_DOTS),
          RecursiveIteratorIterator::LEAVES_ONLY,
          RecursiveIteratorIterator::CATCH_GET_CHILD
      );
      $dirs = [];
      foreach ($it as $f) {
        if (!$f->isFile()) continue;
        $sz = @$f->getSize();
        if ($sz === false) continue;
        $total += $sz;
        $count++;
        $d = dirname((string)$f->getPathname());
        $rel = ltrim(str_replace($target, '', $d), '/\\');
        $top1 = $rel === '' ? '.' : explode(DIRECTORY_SEPARATOR, $rel)[0];
        $dirs[$top1] = ($dirs[$top1] ?? 0) + $sz;
        if ($count > 400000) break; // límite de seguridad
      }
      arsort($dirs);
      json_out([
          'path' => $target,
          'total_bytes' => $total,
          'files' => $count,
          'top_dirs' => array_slice($dirs, 0, 15, true),
          'free_bytes' => @disk_free_space($target),
      ]);

    case 'phpversions':
      $cands = [
          '/opt/alt/php84/usr/bin/php', '/opt/alt/php83/usr/bin/php', '/opt/alt/php82/usr/bin/php',
          '/opt/alt/php81/usr/bin/php', '/opt/alt/php80/usr/bin/php', '/opt/alt/php74/usr/bin/php',
          '/opt/cpanel/ea-php84/root/usr/bin/php', '/opt/cpanel/ea-php83/root/usr/bin/php',
          '/opt/cpanel/ea-php82/root/usr/bin/php', '/opt/cpanel/ea-php81/root/usr/bin/php',
          '/usr/local/lsws/lsphp84/bin/php', '/usr/local/lsws/lsphp83/bin/php',
          '/usr/local/lsws/lsphp82/bin/php', '/usr/local/lsws/lsphp81/bin/php',
          '/usr/local/bin/php', '/usr/bin/php',
      ];
      $found = [];
      foreach (array_unique($cands) as $p) {
        if (!@is_executable($p)) continue;
        $r = run_proc([$p, '-r', 'echo PHP_VERSION;'], 8);
        if ($r['code'] === 0 && trim($r['out']) !== '') {
          $found[] = ['bin' => $p, 'version' => trim($r['out'])];
        }
      }
      json_out(['found' => $found]);

    case 'netcheck':
      $targets = [
          'WordPress.org'        => 'https://wordpress.org',
          'WP API'               => 'https://api.wordpress.org',
          'GitHub (WP-CLI)'      => PHAR_URL,
          'WooCommerce API'      => 'https://woocommerce.com',
          'Jetpack / Automattic' => 'https://jetpack.com',
          'Cloudflare API'       => 'https://api.cloudflare.com/client/v4/ips',
          'Google Fonts/APIs'    => 'https://fonts.googleapis.com',
          'Packagist (Composer)' => 'https://repo.packagist.org',
      ];
      $res = [];
      foreach ($targets as $name => $url) {
        $t = microtime(true);
        $ok = false; $code = null;
        if (function_exists('curl_init')) {
          $ch = curl_init($url);
          curl_setopt_array($ch, [CURLOPT_NOBODY => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 10]);
          curl_exec($ch);
          $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
          $ok = $code > 0 && $code < 500;
          curl_close($ch);
        } else {
          $h = @get_headers($url);
          $ok = is_array($h);
        }
        $res[] = ['name' => $name, 'ok' => $ok, 'code' => $code, 'ms' => (int)round((microtime(true) - $t) * 1000)];
      }
      json_out(['results' => $res]);

    case 'ipinfo':
      $t = microtime(true);
      $public_ip = http_get('https://api.ipify.org') ?: http_get('https://icanhazip.com');
      $public_ip = trim((string)$public_ip);
      $domain = $_SERVER['HTTP_HOST'] ?? 'Desconocido';
      $dns_ip = $domain !== 'Desconocido' ? gethostbyname($domain) : 'N/A';
      $is_cf = isset($_SERVER['HTTP_CF_RAY']) || isset($_SERVER['HTTP_CF_CONNECTING_IP']);
      $real_client_ip = $_SERVER['HTTP_CF_CONNECTING_IP'] ?? $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'Desconocida';

      json_out([
          'server_ip_local'   => $_SERVER['SERVER_ADDR'] ?? 'Desconocida',
          'server_ip_public'  => $public_ip ?: 'No se pudo detectar (bloqueado por firewall)',
          'domain'            => $domain,
          'domain_dns_ip'     => $dns_ip,
          'client_ip'         => $real_client_ip,
          'cloudflare_active' => $is_cf,
          'cf_ray'            => $_SERVER['HTTP_CF_RAY'] ?? 'N/A',
          'ms'                => (int)round((microtime(true) - $t) * 1000)
      ]);

    case 'packages':
      if (!$php || !$phar) json_out(['error' => 'PHP o wp-cli.phar no disponibles.']);
      $r = run_proc(build_cmd($php, $phar, $wp, ['package', 'browse', '--format=json']), 60, $wp);
      json_out($r);

    case 'cmddump':
      if (!$php || !$phar) json_out(['error' => 'PHP o wp-cli.phar no disponibles.']);
      foreach ([[], ['skip_plugins' => 1, 'skip_themes' => 1]] as $opt) {
        $r = run_proc(build_cmd($php, $phar, $wp, ['cli', 'cmd-dump'], $opt), 90, $wp);
        $p = strpos($r['out'], '{');
        if ($p !== false) {
          $j = json_decode(substr($r['out'], $p), true);
          if (is_array($j)) json_out(['tree' => $j]);
        }
      }
      json_out(['error' => 'No se pudo obtener la lista de comandos.', 'detail' => ($r['err'] ?? '')]);
  }
  json_out(['error' => 'Acción desconocida'], 400);
}

// ---------------------- Páginas de login / generador ----------------------
function page_shell(string $title, string $body): void
{
  echo '<!doctype html><html lang="es"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . htmlspecialchars($title) . '</title><style>
    *{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:#0d1117;color:#c9d1d9;font:15px/1.5 system-ui,-apple-system,Segoe UI,Roboto,sans-serif}
    .box{width:min(420px,92vw);background:#161b22;border:1px solid #30363d;border-radius:12px;padding:28px}
    h1{margin:0 0 6px;font-size:20px;color:#fff}p{color:#8b949e;margin:0 0 18px;font-size:13px}
    input{width:100%;padding:11px 12px;margin-bottom:12px;background:#0d1117;border:1px solid #30363d;border-radius:8px;color:#e6edf3;font-size:15px}
    input:focus{outline:none;border-color:#2f81f7}button{width:100%;padding:11px;border:0;border-radius:8px;background:#2f81f7;color:#fff;font-weight:600;font-size:15px;cursor:pointer}
    button:hover{background:#388bfd}.err{background:#3d1d20;border:1px solid #6e2b30;color:#ff9aa2;padding:9px 12px;border-radius:8px;margin-bottom:12px;font-size:13px}
    code,textarea{display:block;width:100%;word-break:break-all;background:#0d1117;border:1px solid #30363d;border-radius:8px;padding:10px;color:#7ee787;font-size:13px}
    </style></head><body><div class="box">' . $body . '</div></body></html>';
  exit;
}

if (PANEL_PASSWORD_HASH === '') {
  $out = '';
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['gen']) && strlen((string)$_POST['gen']) >= 8) {
    $h = password_hash((string)$_POST['gen'], PASSWORD_DEFAULT);
    $out = '<p style="margin-top:14px">Copia este hash en <b>PANEL_PASSWORD_HASH</b> (entre comillas simples) y vuelve a subir el archivo:</p><code>' . htmlspecialchars($h) . '</code>';
  }
  page_shell('Configurar panel', '<h1>⚙️ Configurar WP-CLI Panel</h1><p>Aún no hay contraseña. Escribe una (mín. 8 caracteres) para generar su hash. No se guarda nada en el servidor.</p>
    <form method="post"><input type="password" name="gen" placeholder="Nueva contraseña" minlength="8" required autofocus><button>Generar hash</button></form>' . $out);
}

if (!is_logged()) {
  $err = '';
  if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pw'])) {
    $st = throttle_state();
    if ($st['n'] >= 5) {
      $err = 'Demasiados intentos. Espera 15 minutos.';
    } elseif (hash_equals($_SESSION['csrf'], (string)($_POST['csrf'] ?? '')) && password_verify((string)$_POST['pw'], PANEL_PASSWORD_HASH)) {
      session_regenerate_id(true);
      $_SESSION['auth'] = true;
      @unlink(throttle_file());
      header('Location: ' . strtok($_SERVER['REQUEST_URI'], '?'));
      exit;
    } else {
      throttle_fail();
      sleep(1);
      $err = 'Contraseña incorrecta.';
    }
  }
  page_shell('WP-CLI Panel', '<h1>🔐 WP-CLI Panel</h1><p>Acceso restringido</p>' .
      ($err ? '<div class="err">' . htmlspecialchars($err) . '</div>' : '') .
      '<form method="post"><input type="hidden" name="csrf" value="' . htmlspecialchars($_SESSION['csrf']) . '"><input type="password" name="pw" placeholder="Contraseña" required autofocus><button>Entrar</button></form>');
}

// ---------------------- Panel ----------------------
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store');
$html = <<<'HTML'
<!doctype html>
<html lang="es">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow">
<title>WP-CLI Panel</title>
<style>
:root{--bg:#0d1117;--bg2:#161b22;--bg3:#1c2330;--bd:#30363d;--tx:#c9d1d9;--mut:#8b949e;--ac:#2f81f7;--ok:#3fb950;--er:#f85149;--wr:#d29922}
*{box-sizing:border-box}
html,body{height:100%}
body{margin:0;background:var(--bg);color:var(--tx);font:14px/1.45 system-ui,-apple-system,Segoe UI,Roboto,sans-serif;display:flex;flex-direction:column}
header{display:flex;align-items:center;gap:14px;padding:10px 16px;background:var(--bg2);border-bottom:1px solid var(--bd);flex-wrap:wrap}
header h1{font-size:16px;margin:0;color:#fff;white-space:nowrap}
.chips{display:flex;gap:8px;flex-wrap:wrap;flex:1}
.chip{background:var(--bg3);border:1px solid var(--bd);border-radius:20px;padding:3px 10px;font-size:12px;color:var(--mut)}
.chip b{color:var(--tx);font-weight:600}
.chip.ok b{color:var(--ok)}.chip.bad b{color:var(--er)}
.btn{background:var(--bg3);color:var(--tx);border:1px solid var(--bd);border-radius:7px;padding:6px 12px;cursor:pointer;font-size:13px;text-decoration:none;display:inline-block}
.btn:hover{border-color:var(--ac);color:#fff}
.btn.pri{background:var(--ac);border-color:var(--ac);color:#fff}
.btn.pri:hover{background:#388bfd}
.btn.warn{border-color:var(--wr);color:var(--wr)}
main{flex:1;display:flex;min-height:0}
aside{width:310px;background:var(--bg2);border-right:1px solid var(--bd);display:flex;flex-direction:column;min-height:0}
aside .top{padding:10px;border-bottom:1px solid var(--bd);display:flex;gap:6px;flex-direction:column}
input[type=text],input[type=search]{width:100%;padding:8px 10px;background:var(--bg);border:1px solid var(--bd);border-radius:7px;color:#e6edf3;font:inherit}
input:focus{outline:none;border-color:var(--ac)}
#list{overflow:auto;flex:1;padding:6px}
details{margin-bottom:4px}
summary{cursor:pointer;padding:6px 8px;border-radius:6px;font-weight:600;color:#e6edf3;list-style:none;user-select:none}
summary::-webkit-details-marker{display:none}
summary::before{content:"▸ ";color:var(--mut)}
details[open]>summary::before{content:"▾ "}
summary:hover{background:var(--bg3)}
summary .n{float:right;color:var(--mut);font-weight:400;font-size:12px}
.cmd{display:block;width:100%;text-align:left;background:none;border:0;color:var(--tx);padding:5px 8px 5px 22px;cursor:pointer;border-radius:5px;font:12.5px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.cmd:hover{background:var(--bg3);color:#fff}
.cmd small{display:block;color:var(--mut);font:11.5px system-ui,sans-serif}
.cmd.danger{color:#ff9aa2}
section{flex:1;display:flex;flex-direction:column;min-width:0}
#out{flex:1;overflow:auto;padding:14px 16px;font:13px/1.5 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;background:var(--bg)}
.blk{margin-bottom:16px;border-left:3px solid var(--bd);padding-left:12px;position:relative}
.blk.ok{border-color:var(--ok)}.blk.err{border-color:var(--er)}
.blk .p{color:#58a6ff;font-weight:700;word-break:break-all}
.blk pre{margin:6px 0 0;white-space:pre-wrap;word-break:break-word;color:#e6edf3}
.blk pre.e{color:#ff9aa2}
.blk .f{color:var(--mut);font-size:11.5px;margin-top:4px}
.blk .cp{position:absolute;right:0;top:0;background:none;border:0;color:var(--mut);cursor:pointer;font-size:12px}
.blk .cp:hover{color:#fff}
.welcome{color:var(--mut)}
.bar{border-top:1px solid var(--bd);background:var(--bg2);padding:10px 12px}
.row{display:flex;gap:8px;align-items:center}
.prompt{color:#58a6ff;font:700 14px ui-monospace,monospace}
#cmd{font:14px ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
.opts{display:flex;gap:14px;flex-wrap:wrap;margin-top:8px;font-size:12.5px;color:var(--mut);align-items:center}
.opts label{display:flex;gap:5px;align-items:center;cursor:pointer}
.opts input[type=text]{width:260px;padding:4px 8px;font-size:12px}
#hint{font-size:12px;color:var(--wr);margin-top:6px;min-height:16px;font-family:ui-monospace,monospace;word-break:break-all}
.quick{display:flex;gap:6px;flex-wrap:wrap;margin-top:8px}
.spin{display:inline-block;width:12px;height:12px;border:2px solid var(--bd);border-top-color:var(--ac);border-radius:50%;animation:s .7s linear infinite;vertical-align:-1px;margin-right:6px}
@keyframes s{to{transform:rotate(360deg)}}
#tg{display:none}
@media(max-width:820px){
 aside{position:fixed;z-index:10;top:0;bottom:0;left:-330px;width:310px;transition:left .2s}
 aside.open{left:0;box-shadow:0 0 40px #000}
 #tg{display:inline-block}
}
::-webkit-scrollbar{width:10px;height:10px}::-webkit-scrollbar-thumb{background:#30363d;border-radius:6px}
.modal{display:none;position:fixed;inset:0;background:#000a;z-index:50;align-items:center;justify-content:center}
.modal.open{display:flex}
.modalbox{width:min(480px,92vw);background:var(--bg2);border:1px solid var(--bd);border-radius:12px;padding:16px}
.modalhead{display:flex;justify-content:space-between;align-items:center;margin-bottom:4px}
.modalhead b{color:#fff;font-size:15px}
.muted{color:var(--mut);font-size:12.5px;margin:0 0 12px}
.toolgrid{display:flex;flex-direction:column;gap:8px}
.toolgrid .btn{text-align:left}

/* Estilos para el Dropdown de Modo y Loader Global */
select.btn{appearance:none;background:var(--bg3) url("data:image/svg+xml;charset=US-ASCII,%3Csvg%20xmlns%3D%22http%3A%2F%2Fwww.w3.org%2F2000%2Fsvg%22%20width%3D%22292.4%22%20height%3D%22292.4%22%3E%3Cpath%20fill%3D%22%23c9d1d9%22%20d%3D%22M287%2069.4a17.6%2017.6%200%200%200-13-5.4H18.4c-5%200-9.3%201.8-12.9%205.4A17.6%2017.6%200%200%200%200%2082.2c0%205%201.8%209.3%205.4%2012.9l128%20127.9c3.6%203.6%207.8%205.4%2012.8%205.4s9.2-1.8%2012.8-5.4L287%2095c3.5-3.5%205.4-7.8%205.4-12.8%200-5-1.9-9.2-5.5-12.8z%22%2F%3E%3C%2Fsvg%3E") no-repeat right .7rem top 50%;background-size:.65rem auto;padding-right:1.8rem;outline:none}
select.btn:focus{border-color:var(--ac)}
#globalLoader {display: none; position: fixed; inset: 0; background: rgba(13, 17, 23, 0.85);backdrop-filter: blur(4px);z-index: 9999; align-items: center; justify-content: center; flex-direction: column; color: #fff;}
#globalLoader.active {display: flex;}
.loader-spin {width: 48px; height: 48px; border: 4px solid var(--bd);border-top-color: var(--ac); border-radius: 50%;animation: s 0.7s linear infinite; margin-bottom: 16px;}
#loaderText {font-size: 16px; font-weight: 600; color: var(--tx);}
</style>
</head>
<body>
<!-- Overlay de Carga Global -->
<div id="globalLoader">
  <div class="loader-spin"></div>
  <div id="loaderText">Procesando...</div>
</div>

<header>
  <button class="btn" id="tg">☰</button>
  <h1>⚡ WP-CLI Panel</h1>
  <div class="chips" id="chips"></div>
  <button class="btn pri" id="updAll">⬆ Actualizar plugins</button>
  <button class="btn warn" id="install" style="display:none">⬇ Instalar WP-CLI</button>
  <button class="btn" id="toolsBtn">🧰 Utilidades</button>
  <button class="btn" id="dl">Descargar log</button>
  <button class="btn" id="clr">Limpiar</button>
  <a class="btn" href="?logout=1">Salir</a>
</header>
<main>
  <aside id="side">
    <div class="top">
      <input type="search" id="q" placeholder="Buscar comando…">
      <button class="btn" id="dump">📚 Cargar TODOS (cmd-dump)</button>
    </div>
    <div id="list"></div>
  </aside>
  <section>
    <div id="out"><div class="welcome">Selecciona un comando de la izquierda o usa la terminal libre. <b>Enter</b> ejecuta, <b>↑ ↓</b> recorre el historial.</div></div>
    <div class="bar">
      <div class="row">
        <select id="cmdMode" class="btn" title="Modo de ejecución">
          <option value="wp">WP-CLI</option>
          <option value="shell">OS Shell</option>
        </select>
        <span class="prompt" id="promptPrefix">wp</span>
        <input type="text" id="cmd" placeholder="plugin list --status=active" autocomplete="off" spellcheck="false">
        <button class="btn pri" id="run">Ejecutar</button>
      </div>
      <div id="hint"></div>
      <div class="opts" id="wpOpts">
        <label><input type="checkbox" id="sp"> --skip-plugins</label>
        <label><input type="checkbox" id="st"> --skip-themes</label>
        <label><input type="checkbox" id="yes"> --yes (auto-confirmar)</label>
        <label>Ruta WP: <input type="text" id="wppath" placeholder="(autodetectada)"></label>
      </div>
      <div class="quick" id="quick"></div>
    </div>
  </section>
</main>

<div id="toolsModal" class="modal">
  <div class="modalbox">
    <div class="modalhead"><b>🧰 Utilidades del servidor</b><button class="btn" id="toolsClose">✕</button></div>
    <p class="muted">Diagnóstico de solo lectura. No ejecutan comandos arbitrarios del sistema.</p>
    <div class="toolgrid">
      <button class="btn" data-tool="phpinfo">🐘 Info de PHP</button>
      <button class="btn" data-tool="phpversions">🔎 Versiones de PHP en el servidor</button>
      <button class="btn" data-tool="diskusage">💾 Uso de disco (carpeta de WP)</button>
      <button class="btn" data-tool="ipinfo">🌍 Info de IP, Dominio y Cloudflare</button>
      <button class="btn" data-tool="netcheck">🌐 Comprobar conectividad saliente</button>
      <button class="btn" data-tool="packages">📦 Paquetes WP-CLI disponibles</button>
    </div>
  </div>
</div>

<script>
const CSRF='__CSRF__';
const $=s=>document.querySelector(s);
const out=$('#out'),cmdI=$('#cmd');
let busy=false,hist=[],hi=-1,logText='';

function setBusyOverlay(isBusy, text = 'Procesando...') {
  const overlay = $('#globalLoader');
  const txt = $('#loaderText');
  if (isBusy) {
    txt.textContent = text;
    overlay.classList.add('active');
  } else {
    overlay.classList.remove('active');
  }
}

try{hist=JSON.parse(localStorage.getItem('wcp_h')||'[]');$('#wppath').value=localStorage.getItem('wcp_p')||''}catch(e){}

// Evento cambio de Modo WP-CLI vs Shell
$('#cmdMode').addEventListener('change', e => {
  const m = e.target.value;
  $('#promptPrefix').textContent = m === 'wp' ? 'wp' : '$';
  $('#cmd').placeholder = m === 'wp' ? 'plugin list --status=active' : 'ls -la | grep php';
  $('#wpOpts').style.opacity = m === 'wp' ? '1' : '0.4';
  $('#wpOpts').style.pointerEvents = m === 'wp' ? 'auto' : 'none';
  cmdI.focus();
});

async function api(a,d={}){
  d.path=$('#wppath').value.trim();
  const r=await fetch(location.pathname+'?api='+a,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':CSRF},body:JSON.stringify(d)});
  if(r.status===401){location.reload();return {error:'Sesión expirada'}}
  try{return await r.json()}catch(e){return {error:'Respuesta inválida del servidor (HTTP '+r.status+')'}}
}

/* ---------- Catálogo ---------- */
const G=[
['Core',[
['core version --extra','Versión de WP y extras'],['core check-update','Buscar actualizaciones'],['core update','Actualizar WordPress'],['core update --minor','Solo actualizaciones menores'],['core update-db','Actualizar base de datos'],['core verify-checksums','Verificar integridad de archivos'],['core download --locale=es_ES --force','Descargar WP en español'],['core is-installed --network','¿Está instalado? (multisitio)'],['core install --url=<url> --title=<título> --admin_user=<user> --admin_email=<email>','Instalar WordPress'],['core language list --status=installed','Idiomas instalados']]],
['Plugins',[
['plugin list','Listar plugins'],['plugin list --status=active','Solo activos'],['plugin list --update=available','Con actualización'],['plugin status','Estado resumido'],['plugin install <slug> --activate','Instalar y activar'],['plugin activate <slug>','Activar'],['plugin activate --all','Activar todos'],['plugin deactivate <slug>','Desactivar'],['plugin deactivate --all','Desactivar TODOS (diagnóstico)'],['plugin update --all','Actualizar todos'],['plugin update <slug>','Actualizar uno'],['plugin delete <slug>','Eliminar'],['plugin search <término>','Buscar en WordPress.org'],['plugin verify-checksums --all','Verificar integridad'],['plugin get <slug>','Detalles'],['plugin is-installed <slug>','¿Instalado?'],['plugin auto-updates enable --all','Activar auto-updates']]],
['Temas',[
['theme list','Listar temas'],['theme status','Estado'],['theme install <slug> --activate','Instalar y activar'],['theme activate <slug>','Activar'],['theme update --all','Actualizar todos'],['theme delete <slug>','Eliminar'],['theme search <término>','Buscar'],['theme mod list','Ver theme mods'],['theme mod get --all','Todos los mods'],['theme is-installed <slug>','¿Instalado?']]],
['Usuarios',[
['user list','Listar usuarios'],['user list --role=administrator','Solo administradores'],['user get <id|login>','Ver usuario'],['user create <login> <email> --role=administrator --user_pass=<clave>','Crear usuario'],['user update <id> --user_pass=<nueva>','Cambiar contraseña'],['user delete <id> --reassign=<id>','Eliminar y reasignar'],['user set-role <id> <rol>','Cambiar rol'],['user add-role <id> <rol>','Añadir rol'],['user remove-role <id> <rol>','Quitar rol'],['user reset-password <id>','Enviar reset por correo'],['user generate --count=5','Generar usuarios de prueba'],['user meta list <id>','Meta del usuario'],['user session destroy <id> --all','Cerrar sesiones'],['user application-password list <id>','App passwords']]],
['Opciones',[
['option get siteurl','URL del sitio'],['option get home','URL de inicio'],['option update siteurl <url>','Cambiar siteurl'],['option update home <url>','Cambiar home'],['option update blogname "<nombre>"','Cambiar título'],['option update blog_public 0','Ocultar a buscadores'],['option list --search="*url*"','Buscar opciones'],['option list --autoload=on --format=count','Contar autoload'],['option add <clave> <valor>','Añadir'],['option delete <clave>','Eliminar'],['option patch update <opción> <clave> <valor>','Parchear array']]],
['Entradas / Páginas',[
['post list','Listar entradas'],['post list --post_type=page','Listar páginas'],['post list --post_status=draft','Borradores'],['post list --post_type=any --format=count','Contar todo'],['post get <id>','Ver entrada'],['post create --post_title="<título>" --post_status=publish','Crear'],['post update <id> --post_status=publish','Actualizar'],['post delete <id> --force','Eliminar definitivamente'],['post generate --count=10','Generar contenido de prueba'],['post meta list <id>','Meta de entrada'],['post term list <id> category','Términos'],['post-type list','Tipos de contenido']]],
['Comentarios',[
['comment list --status=hold','Pendientes'],['comment list --status=spam','Spam'],['comment approve <id>','Aprobar'],['comment spam <id>','Marcar spam'],['comment delete <id> --force','Eliminar'],['comment recount <post_id>','Recontar'],['comment generate --count=10','Generar de prueba']]],
['Taxonomías',[
['taxonomy list','Taxonomías'],['term list category','Categorías'],['term list post_tag','Etiquetas'],['term create category "<nombre>"','Crear categoría'],['term update category <id> --name="<nombre>"','Renombrar'],['term delete category <id>','Eliminar'],['term generate category --count=5','Generar']]],
['Medios',[
['media regenerate --yes','Regenerar miniaturas'],['media regenerate --only-missing --yes','Solo faltantes'],['media image-size','Tamaños de imagen'],['media import <archivo|url>','Importar'],['media fix-orientation --yes','Corregir orientación']]],
['Caché / Transients',[
['cache flush','Vaciar caché de objetos'],['cache type','Tipo de caché'],['transient delete --expired','Borrar transients expirados'],['transient delete --all','Borrar TODOS los transients'],['transient get <clave>','Ver transient'],['rewrite flush --hard','Regenerar permalinks'],['rewrite list','Listar reglas'],['rewrite structure "/%postname%/"','Estructura de enlaces']]],
['Cron',[
['cron event list','Eventos programados'],['cron event run --due-now','Ejecutar pendientes'],['cron event run <hook>','Ejecutar un hook'],['cron event delete <hook>','Eliminar hook'],['cron event schedule <hook> now hourly','Programar evento'],['cron schedule list','Intervalos'],['cron test','Probar WP-Cron']]],
['Base de datos',[
['db check','Comprobar tablas'],['db optimize','Optimizar'],['db repair','Reparar'],['db size --tables','Tamaño por tabla'],['db size --size_format=mb','Tamaño total (MB)'],['db tables','Listar tablas'],['db prefix','Prefijo de tablas'],['db export backup-$(date).sql','Exportar (usa nombre fijo)'],['db export backup.sql --add-drop-table','Exportar backup.sql'],['db import backup.sql','Importar'],['db query "SELECT option_name FROM wp_options LIMIT 10"','Consulta SQL'],['db search <texto> --all-tables','Buscar texto'],['db columns wp_posts','Columnas'],['db clean --yes','Limpiar tablas huérfanas'],['db reset --yes','⚠ BORRA toda la BD']]],
['Buscar y reemplazar',[
['search-replace "<viejo>" "<nuevo>" --dry-run --all-tables','Simulación (recomendado)'],['search-replace "<viejo>" "<nuevo>" --all-tables --skip-columns=guid','Ejecutar real'],['search-replace "http://" "https://" --all-tables --dry-run','HTTP → HTTPS (simulación)'],['search-replace "http://" "https://" --all-tables --skip-columns=guid','HTTP → HTTPS']]],
['Config / Mantenimiento',[
['config list','Constantes de wp-config'],['config get DB_NAME','Leer constante'],['config set WP_DEBUG true --raw','Activar WP_DEBUG'],['config set WP_DEBUG false --raw','Desactivar WP_DEBUG'],['config set WP_MEMORY_LIMIT 256M','Límite de memoria'],['config shuffle-salts','Regenerar salts (cierra sesiones)'],['config path','Ruta de wp-config'],['config has <constante>','¿Existe?'],['maintenance-mode status','Estado'],['maintenance-mode activate','Activar mantenimiento'],['maintenance-mode deactivate','Desactivar mantenimiento']]],
['Multisitio',[
['site list','Listar sitios'],['site create --slug=<slug> --title=<título> --email=<email>','Crear sitio'],['site delete <id> --yes','Eliminar sitio'],['site activate <id>','Activar'],['site deactivate <id>','Desactivar'],['site archive <id>','Archivar'],['site option get siteurl','Opción por sitio'],['super-admin list','Super administradores'],['super-admin add <user>','Añadir super admin'],['network meta list 1','Meta de red']]],
['Roles / Capacidades',[
['role list','Listar roles'],['role create <rol> "<Nombre>"','Crear rol'],['role delete <rol>','Eliminar rol'],['role reset --all','Restaurar roles'],['cap list administrator','Capacidades'],['cap add <rol> <cap>','Añadir cap'],['cap remove <rol> <cap>','Quitar cap']]],
['Menús / Widgets',[
['menu list','Listar menús'],['menu create "<nombre>"','Crear menú'],['menu item list <menú>','Items'],['menu location list','Ubicaciones'],['widget list <sidebar>','Widgets de un sidebar'],['sidebar list','Sidebars']]],
['Idiomas',[
['language core list --status=installed','Idiomas del core'],['language core install es_ES','Instalar español'],['language core activate es_ES','Activar español'],['language core update','Actualizar traducciones'],['language plugin update --all','Traducciones de plugins'],['language theme update --all','Traducciones de temas'],['site switch-language es_ES','Cambiar idioma del sitio']]],
['Export / Import',[
['export --dir=. --skip_comments','Exportar WXR'],['import <archivo.xml> --authors=create','Importar WXR'],['block-type list','Bloques registrados'],['embed provider list','Proveedores oEmbed']]],
['Scaffold',[
['scaffold plugin <slug>','Crear esqueleto de plugin'],['scaffold child-theme <slug> --parent_theme=<padre>','Tema hijo'],['scaffold post-type <slug>','Post type']]],
['WP-CLI',[
['--info','Información del entorno'],['cli version','Versión'],['cli info','Info detallada'],['cli check-update','Buscar actualización'],['cli update --yes','Actualizar WP-CLI'],['cli cmd-dump','Volcado JSON de comandos'],['cli alias list','Alias'],['package list','Paquetes'],['help','Ayuda general'],['help plugin install','Ayuda de un comando'],['eval "echo 1;"','🔒 Bloqueado por defecto']]],
];
const QUICK=['core version','plugin list','plugin update --all','theme list','cache flush','rewrite flush --hard','transient delete --expired','cron event run --due-now','db optimize','core verify-checksums','user list --role=administrator','option get siteurl'];

/* ---------- Sidebar ---------- */
const list=$('#list');
let dumpItems=null;
function render(filter=''){
  const f=filter.toLowerCase().trim();
  list.innerHTML='';
  const mk=(c,d,syn)=>{
    const b=document.createElement('button');
    b.className='cmd'+(/db reset|drop|--force|delete|BORRA|eval/.test(c+d)?' danger':'');
    b.textContent=c;
    if(d){const s=document.createElement('small');s.textContent=d;b.appendChild(s)}
    b.onclick=()=>pick(c,syn);
    return b;
  };
  const groups=G.map(([n,items])=>[n,items.filter(([c,d])=>!f||(c+' '+d).toLowerCase().includes(f))]).filter(([,i])=>i.length);
  groups.forEach(([n,items])=>{
    const d=document.createElement('details');
    if(f)d.open=true;
    const s=document.createElement('summary');
    s.innerHTML='';s.append(n);
    const sp=document.createElement('span');sp.className='n';sp.textContent=items.length;s.appendChild(sp);
    d.appendChild(s);
    items.forEach(([c,dd])=>d.appendChild(mk(c,dd)));
    list.appendChild(d);
  });
  if(dumpItems){
    const its=dumpItems.filter(x=>!f||(x.n+' '+x.d).toLowerCase().includes(f)).slice(0,400);
    if(its.length){
      const d=document.createElement('details');d.open=!!f;
      const s=document.createElement('summary');s.append('Todos (cmd-dump)');
      const sp=document.createElement('span');sp.className='n';sp.textContent=its.length;s.appendChild(sp);
      d.appendChild(s);
      its.forEach(x=>d.appendChild(mk(x.n,x.d,x.s)));
      list.appendChild(d);
    }
  }
  if(!list.children.length)list.innerHTML='<div style="padding:12px;color:var(--mut)">Sin resultados</div>';
}
function pick(c,syn){
  // Autocambiar a WP-CLI al elegir del catálogo
  $('#cmdMode').value = 'wp';
  $('#cmdMode').dispatchEvent(new Event('change'));
  
  const hasPh=/<[^>]+>/.test(c);
  cmdI.value=c+(hasPh?'':' ');
  $('#hint').textContent=syn?('wp '+c+' '+syn):(hasPh?'Reemplaza los valores entre < > antes de ejecutar.':'');
  cmdI.focus();
  const m=cmdI.value.match(/<[^>]+>/);
  if(m){cmdI.setSelectionRange(m.index,m.index+m[0].length)}
  $('#side').classList.remove('open');
}
$('#q').oninput=e=>render(e.target.value);
$('#tg').onclick=()=>$('#side').classList.toggle('open');

$('#dump').onclick=async()=>{
  setBusyOverlay(true, 'Cargando listado de comandos...');
  const b=$('#dump');b.disabled=true;
  const r=await api('cmddump');
  b.disabled=false;
  setBusyOverlay(false);
  
  if(r.error){addBlock('wp','cli cmd-dump',null,r.error+(r.detail?'\n'+r.detail:''),1,0);return}
  const flat=[];
  (function walk(n,prefix){
    (n.subcommands||[]).forEach(s=>{
      const full=(prefix+' '+s.name).trim();
      if(s.subcommands&&s.subcommands.length){walk(s,full)}
      else flat.push({n:full,d:(s.description||'').split('\n')[0],s:s.synopsis||''});
    });
  })(r.tree,'');
  dumpItems=flat.sort((a,b)=>a.n.localeCompare(b.n));
  render($('#q').value);
  addBlock('sistema','(carga local)','Se cargaron '+flat.length+' comandos desde WP-CLI. Búscalos en la lista de la izquierda.',null,0,0);
};

/* ---------- Salida ---------- */
function addBlock(mode,cmd,so,se,code,ms){
  const w=out.querySelector('.welcome');if(w)w.remove();
  const b=document.createElement('div');
  b.className='blk '+(code===0?'ok':'err');
  
  const p=document.createElement('div');p.className='p';
  const prefix = mode === 'wp' ? '$ wp ' : (mode === 'sistema' ? '' : '$ ');
  p.textContent = prefix + cmd;
  b.appendChild(p);
  
  const cp=document.createElement('button');cp.className='cp';cp.textContent='copiar';
  b.appendChild(cp);
  if(so){const x=document.createElement('pre');x.textContent=so;b.appendChild(x)}
  if(se){const x=document.createElement('pre');x.className='e';x.textContent=se;b.appendChild(x)}
  const f=document.createElement('div');f.className='f';
  f.textContent='exit '+code+(ms?' · '+(ms/1000).toFixed(2)+'s':'')+' · '+new Date().toLocaleTimeString();
  b.appendChild(f);
  cp.onclick=()=>{navigator.clipboard&&navigator.clipboard.writeText((so||'')+(se||''));cp.textContent='¡copiado!';setTimeout(()=>cp.textContent='copiar',1200)};
  out.appendChild(b);
  while(out.children.length>60)out.removeChild(out.firstChild);
  out.scrollTop=out.scrollHeight;
  logText+= prefix + cmd +'\n'+(so||'')+(se?'\n[stderr]\n'+se:'')+'\n[exit '+code+']\n\n';
  return b;
}

/* ---------- Ejecutar ---------- */
const DANGER=/\b(db (reset|drop|import|clean)|site (empty|delete)|(plugin|theme|user|post|comment|term) delete|core update|search-replace(?!.*--dry-run)|config shuffle-salts|role reset|plugin deactivate --all)\b/;
async function run(raw = null, forceMode = null){
  const mode = forceMode || $('#cmdMode').value;
  let cmd = (raw || cmdI.value).trim();
  if (mode === 'wp') cmd = cmd.replace(/^wp\s+/,'');
  
  if(!cmd||busy)return;
  if(/<[^>]+>/.test(cmd)){$('#hint').textContent='⚠ Reemplaza los valores entre < > antes de ejecutar.';return}
  if(mode === 'wp' && DANGER.test(cmd)&&!confirm('Este comando puede modificar o borrar datos:\n\nwp '+cmd+'\n\n¿Continuar?'))return;
  
  hist=hist.filter(h=>h!==cmd);hist.push(cmd);hist=hist.slice(-100);hi=-1;
  try{localStorage.setItem('wcp_h',JSON.stringify(hist));localStorage.setItem('wcp_p',$('#wppath').value)}catch(e){}
  
  busy=true;
  $('#run').disabled=true;
  setBusyOverlay(true, 'Ejecutando: ' + (mode === 'wp' ? 'wp ' : '') + cmd);
  
  const r=await api('run',{cmd, mode, skip_plugins:$('#sp').checked,skip_themes:$('#st').checked,yes:$('#yes').checked});
  
  busy=false;
  $('#run').disabled=false;
  setBusyOverlay(false);
  
  if(r.error){addBlock(mode,cmd,null,r.error,1,0)}
  else{
    let se=(r.err||'').trim();
    if(r.timeout)se+=(se?'\n':'')+'⏱ Tiempo agotado: el comando fue detenido.';
    addBlock(mode,cmd,(r.out||'').replace(/\s+$/,''),se,r.code,r.ms);
  }
  cmdI.value='';$('#hint').textContent='';cmdI.focus();
}

$('#run').onclick=()=>run();
cmdI.addEventListener('keydown',e=>{
  if(e.key==='Enter'){e.preventDefault();run()}
  else if(e.key==='ArrowUp'){e.preventDefault();if(hist.length){hi=hi<0?hist.length-1:Math.max(0,hi-1);cmdI.value=hist[hi]}}
  else if(e.key==='ArrowDown'){e.preventDefault();if(hi>=0){hi++;if(hi>=hist.length){hi=-1;cmdI.value=''}else cmdI.value=hist[hi]}}
});
$('#clr').onclick=()=>{out.innerHTML='';};
$('#dl').onclick=()=>{
  const a=document.createElement('a');
  a.href=URL.createObjectURL(new Blob([logText||'(vacío)'],{type:'text/plain'}));
  a.download='wpcli-log-'+Date.now()+'.txt';a.click();
};
QUICK.forEach(c=>{
  const b=document.createElement('button');b.className='btn';b.textContent=c;
  b.onclick=()=>{
    $('#cmdMode').value = 'wp';
    $('#cmdMode').dispatchEvent(new Event('change'));
    run(c, 'wp');
  };
  $('#quick').appendChild(b);
});

/* ---------- Info / instalación ---------- */
function chip(l,v,ok){
  const s=document.createElement('span');
  s.className='chip'+(ok===true?' ok':ok===false?' bad':'');
  s.append(l+': ');const b=document.createElement('b');b.textContent=v;s.appendChild(b);return s;
}
async function info(){
  const r=await api('info');
  const c=$('#chips');c.innerHTML='';
  if(r.error){c.appendChild(chip('Error',r.error,false));return}
  c.appendChild(chip('PHP',r.php?r.php.version:'no encontrado',!!r.php));
  if(r.php)c.appendChild(chip('bin',r.php.bin));
  c.appendChild(chip('WP-CLI',r.wpcli||(r.phar?'?':'no instalado'),!!r.phar));
  c.appendChild(chip('WordPress',r.wp||(r.wp_found?'?':'no detectado'),!!r.wp));
  c.appendChild(chip('Ruta',r.wp_path));
  if(!r.proc_open)c.appendChild(chip('proc_open','DESHABILITADO',false));
  $('#install').style.display=r.phar?'none':'inline-block';
  $('#wppath').placeholder=r.wp_path;
}
$('#install').onclick=async()=>{
  setBusyOverlay(true, 'Descargando WP-CLI...');
  const b=$('#install');b.disabled=true;
  const r=await api('install');
  b.disabled=false;
  setBusyOverlay(false);
  
  addBlock('sistema','(instalar wp-cli.phar)',r.ok?'Instalado en '+r.path:null,r.ok?null:r.error,r.ok?0:1,0);
  info();
};
$('#wppath').addEventListener('change',()=>{try{localStorage.setItem('wcp_p',$('#wppath').value)}catch(e){}info()});

/* ---------- Actualizar todos los plugins (acceso directo) ---------- */
$('#updAll').onclick=()=>{
  if(confirm('¿Actualizar TODOS los plugins activos e inactivos?\n\nwp plugin update --all')){
    $('#cmdMode').value = 'wp';
    $('#cmdMode').dispatchEvent(new Event('change'));
    run('plugin update --all', 'wp');
  }
};

/* ---------- Utilidades (solo lectura) ---------- */
const toolsModal=$('#toolsModal');
$('#toolsBtn').onclick=()=>toolsModal.classList.add('open');
$('#toolsClose').onclick=()=>toolsModal.classList.remove('open');
toolsModal.addEventListener('click',e=>{if(e.target===toolsModal)toolsModal.classList.remove('open')});

function fmtBytes(n){
  if(n==null)return '?';
  const u=['B','KB','MB','GB','TB'];let i=0;n=Number(n);
  while(n>=1024&&i<u.length-1){n/=1024;i++}
  return n.toFixed(i?1:0)+' '+u[i];
}

document.querySelectorAll('[data-tool]').forEach(b=>{
  b.onclick=async()=>{
    toolsModal.classList.remove('open');
    const tool=b.dataset.tool;
    b.disabled=true;
    setBusyOverlay(true, 'Ejecutando utilidad...');
    
    const r=await api(tool);
    
    b.disabled=false;
    setBusyOverlay(false);
    
    if(r.error){addBlock('sistema','(utilidad: '+tool+')',null,r.error,1,0);return}

    if(tool==='phpinfo'){
      const txt='Versión: '+r.version+' ('+r.sapi+')\n'+
        'memory_limit: '+r.memory_limit+'\n'+
        'max_execution_time: '+r.max_execution+'\n'+
        'upload_max_filesize: '+r.upload_max+'\n'+
        'post_max_size: '+r.post_max+'\n'+
        'disable_functions: '+(r.disable_functions||'(ninguna)')+'\n'+
        'Extensiones ('+r.extensions.length+'): '+r.extensions.join(', ');
      addBlock('sistema','(utilidad) info de PHP',txt,null,0,0);
    }
    else if(tool==='phpversions'){
      const txt=r.found.length?r.found.map(f=>f.bin+'  →  PHP '+f.version).join('\n'):'No se encontraron binarios PHP CLI en las rutas habituales.';
      addBlock('sistema','(utilidad) versiones de PHP',txt,null,0,0);
    }
    else if(tool==='diskusage'){
      const top=Object.entries(r.top_dirs||{}).map(([k,v])=>'  '+k+'  —  '+fmtBytes(v)).join('\n');
      const txt='Ruta: '+r.path+'\nArchivos: '+r.files+'\nTamaño total: '+fmtBytes(r.total_bytes)+'\nEspacio libre en disco: '+fmtBytes(r.free_bytes)+'\n\nCarpetas más grandes:\n'+top;
      addBlock('sistema','(utilidad) uso de disco',txt,null,0,0);
    }
    else if(tool==='ipinfo'){
      const txt = '--- Información del Servidor ---\n' +
                  'IP Local del Servidor: ' + r.server_ip_local + '\n' +
                  'IP Pública de Salida: ' + r.server_ip_public + '\n\n' +
                  '--- Información del Dominio ---\n' +
                  'Dominio actual: ' + r.domain + '\n' +
                  'El dominio resuelve a la IP: ' + r.domain_dns_ip + '\n\n' +
                  '--- Estado de Red / Proxy ---\n' +
                  'Tráfico a través de Cloudflare detectado: ' + (r.cloudflare_active ? '✅ SÍ' : '❌ NO') + '\n' +
                  (r.cloudflare_active ? 'Cloudflare Ray ID: ' + r.cf_ray + '\n' : '') +
                  'IP real de tu conexión (Cliente): ' + r.client_ip + '\n\n' +
                  '(Tiempo de análisis: ' + r.ms + 'ms)';
      addBlock('sistema','(utilidad) diagnóstico de red e IP', txt, null, 0, 0);
    }
    else if(tool==='netcheck'){
      const txt=r.results.map(x=>(x.ok?'✅':'❌')+'  '+x.name+'  '+(x.code||'')+'  ('+x.ms+'ms)').join('\n');
      addBlock('sistema','(utilidad) conectividad saliente',txt,null,0,0);
    }
    else if(tool==='packages'){
      addBlock('wp','package browse',(r.out||'').trim()||null,(r.err||'').trim()||null,r.code,0);
    }
  };
});

render();info();cmdI.focus();
</script>
</body>
</html>
HTML;
echo str_replace('__CSRF__', htmlspecialchars($_SESSION['csrf'], ENT_QUOTES), $html);

