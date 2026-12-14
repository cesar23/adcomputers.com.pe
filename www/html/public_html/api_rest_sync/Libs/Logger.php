<?php

namespace Libs;

/**
 * Logger central de la API.
 *
 * - Un archivo fijo por canal: Logs/access.log, Logs/error.log, Logs/auth.log...
 * - Rotacion por tamano: al llegar a LOG_MAX_SIZE_MB se renombra a .1, .2 ... y
 *   se conservan como maximo LOG_MAX_FILES copias. Tamano maximo por canal:
 *   LOG_MAX_SIZE_MB x (LOG_MAX_FILES + 1).
 * - Enmascara contrasenas, tokens y secretos antes de escribir.
 * - Escapa saltos de linea (nadie puede inyectar lineas falsas) y recorta lineas largas.
 *
 * Configuracion en .env (todas opcionales):
 *   LOG_PATH=            carpeta de logs (por defecto <proyecto>/Logs/)
 *   LOG_MAX_SIZE_MB=2
 *   LOG_MAX_FILES=5
 *   LOG_MAX_LINE=2000
 */
class Logger
{
  /** Claves cuyo valor nunca se escribe en un log */
  private const SENSITIVE_KEYS = [
      'password', 'pass', 'passwd', 'pwd', 'clave', 'contrasena',
      'token', 'access_token', 'refresh_token', 'jwt', 'authorization',
      'secret', 'secret_key', 'api_key', 'apikey',
      'consumer_key', 'consumer_secret',
  ];

  private const MASK = '***';

  // ------------------------------------------------------------------
  // API publica
  // ------------------------------------------------------------------

  /** Escribe una linea de texto en un canal (se enmascara y se recorta). */
  public static function write(string $channel, string $text): void
  {
    $line = self::sanitizeLine(self::maskString($text));
    self::append($channel, $line);
  }

  /** Escribe un evento estructurado como una linea JSON. */
  public static function event(string $channel, array $data): void
  {
    $data = ['ts' => date('Y-m-d H:i:s'), 'request_id' => $_SERVER['REQUEST_ID'] ?? null] + $data;
    $json = json_encode(self::maskArray($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
    self::append($channel, self::sanitizeLine((string)$json));
  }

  // ------------------------------------------------------------------
  // Enmascarado
  // ------------------------------------------------------------------

  /** Enmascara recursivamente las claves sensibles de un array. */
  public static function maskArray($data)
  {
    if (is_object($data)) {
      $data = json_decode(json_encode($data), true);
    }
    if (!is_array($data)) {
      return is_string($data) ? self::maskString($data) : $data;
    }
    foreach ($data as $key => $value) {
      if (is_string($key) && in_array(strtolower($key), self::SENSITIVE_KEYS, true)) {
        $data[$key] = self::MASK;
      } else {
        $data[$key] = self::maskArray($value);
      }
    }
    return $data;
  }

  /**
   * Enmascara un texto libre: JSON con claves sensibles, query strings
   * (?token=...&password=...), cabeceras "Bearer ..." y cualquier JWT.
   */
  public static function maskString(string $text): string
  {
    // Si el texto entero es JSON, enmascararlo como array
    $trim = ltrim($text);
    if ($trim !== '' && ($trim[0] === '{' || $trim[0] === '[')) {
      $decoded = json_decode($text, true);
      if (is_array($decoded)) {
        return (string)json_encode(self::maskArray($decoded), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
      }
    }

    $keys = implode('|', array_map('preg_quote', self::SENSITIVE_KEYS));

    // "password":"valor" dentro de JSON incrustado en texto
    $text = preg_replace('/("(?:' . $keys . ')"\s*:\s*)"(?:[^"\\\\]|\\\\.)*"/i', '$1"' . self::MASK . '"', $text);
    // password=valor en query strings o formularios
    $text = preg_replace('/((?:^|[?&\s])(?:' . $keys . ')=)[^&\s]*/i', '$1' . self::MASK, $text);
    // Authorization: Bearer xxx
    $text = preg_replace('/(Bearer\s+)[A-Za-z0-9\-_.=]+/i', '$1' . self::MASK, $text);
    // Cualquier JWT suelto
    $text = preg_replace('/eyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]*/', self::MASK . 'JWT' . self::MASK, $text);

    return (string)$text;
  }

  // ------------------------------------------------------------------
  // Escritura y rotacion
  // ------------------------------------------------------------------

  private static function sanitizeLine(string $line): string
  {
    $line = str_replace(["\r", "\n"], ['\\r', '\\n'], $line);
    $max = (int)($_ENV['LOG_MAX_LINE'] ?? 2000);
    if ($max > 0 && strlen($line) > $max) {
      $line = substr($line, 0, $max) . '... [truncado]';
    }
    return $line;
  }

  private static function logDir(): string
  {
    $dir = $_ENV['LOG_PATH'] ?? '';
    if ($dir === '') {
      $dir = (defined('SYSTEM_PATH') ? SYSTEM_PATH : dirname(__DIR__) . DIRECTORY_SEPARATOR) . 'Logs';
    }
    $dir = rtrim($dir, '/\\');
    if (!is_dir($dir)) {
      @mkdir($dir, 0750, true);
    }
    return $dir;
  }

  private static function append(string $channel, string $line): void
  {
    // Solo nombres de canal simples: evita rutas como ../../algo
    $channel = preg_replace('/[^a-z0-9_]/', '', strtolower($channel));
    if ($channel === '') {
      $channel = 'app';
    }

    $file = self::logDir() . DIRECTORY_SEPARATOR . $channel . '.log';

    try {
      self::rotateIfNeeded($file);
      $isNew = !is_file($file);
      @file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
      if ($isNew) {
        @chmod($file, 0640);
      }
    } catch (\Throwable $e) {
      // Un fallo del log nunca debe tumbar la API
      error_log('[api_rest_sync] Logger: ' . $e->getMessage());
    }
  }

  private static function rotateIfNeeded(string $file): void
  {
    $maxBytes = (int)(((float)($_ENV['LOG_MAX_SIZE_MB'] ?? 2)) * 1024 * 1024);
    $maxFiles = max(1, (int)($_ENV['LOG_MAX_FILES'] ?? 5));

    clearstatcache(true, $file);
    if ($maxBytes <= 0 || !is_file($file) || filesize($file) < $maxBytes) {
      return;
    }

    // Bloqueo para que dos peticiones simultaneas no roten a la vez
    $lock = @fopen($file . '.lock', 'c');
    if ($lock === false) {
      return;
    }
    try {
      if (!flock($lock, LOCK_EX)) {
        return;
      }
      clearstatcache(true, $file);
      if (is_file($file) && filesize($file) >= $maxBytes) {
        if (is_file("$file.$maxFiles")) {
          @unlink("$file.$maxFiles");
        }
        for ($i = $maxFiles - 1; $i >= 1; $i--) {
          if (is_file("$file.$i")) {
            @rename("$file.$i", "$file." . ($i + 1));
          }
        }
        @rename($file, "$file.1");
      }
      flock($lock, LOCK_UN);
    } finally {
      fclose($lock);
    }
  }
}
