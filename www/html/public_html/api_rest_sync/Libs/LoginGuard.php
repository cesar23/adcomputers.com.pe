<?php

namespace Libs;

use Config\App;
use Config\Database;
use Config\Tables;

/**
 * Proteccion del login contra fuerza bruta + historial de accesos.
 *
 * - Cada intento (correcto o fallido) se guarda en la tabla solu_async_api_login_attempts
 *   y en Logs/auth.log (sin contrasenas ni tokens).
 * - Si una IP acumula LOGIN_MAX_ATTEMPTS fallos en LOGIN_WINDOW_MINUTES,
 *   queda bloqueada LOGIN_BLOCK_HOURS horas (tabla solu_async_api_ip_blocks).
 * - Las IPs de LOGIN_IP_WHITELIST se registran pero nunca se bloquean.
 */
class LoginGuard
{
  private const FAIL_RESULTS = ['wrong_password', 'unknown_user', 'inactive'];

  public static function maxAttempts(): int
  {
    return max(1, (int)($_ENV['LOGIN_MAX_ATTEMPTS'] ?? App::LOGIN_MAX_ATTEMPTS));
  }

  public static function windowMinutes(): int
  {
    return max(1, (int)($_ENV['LOGIN_WINDOW_MINUTES'] ?? App::LOGIN_WINDOW_MINUTES));
  }

  public static function blockHours(): int
  {
    return max(1, (int)($_ENV['LOGIN_BLOCK_HOURS'] ?? App::LOGIN_BLOCK_HOURS));
  }

  public static function isWhitelisted(string $ip): bool
  {
    return ClientIp::inList($ip, ClientIp::envList('LOGIN_IP_WHITELIST'));
  }

  /**
   * Devuelve la fecha hasta la que la IP esta bloqueada, o null si no lo esta.
   */
  public static function blockedUntil(string $ip): ?string
  {
    if (self::isWhitelisted($ip)) {
      return null;
    }
    $stmt = Database::connect()->prepare(
        'SELECT blocked_until FROM ' . Tables::IP_BLOCKS . ' WHERE ip = ? AND blocked_until > ?'
    );
    $stmt->execute([$ip, self::now()]);
    $until = $stmt->fetchColumn();
    return $until !== false ? (string)$until : null;
  }

  /**
   * Registra un intento fallido y decide si hay que bloquear.
   * @return array ['blocked' => bool, 'failures' => int, 'remaining' => int, 'blocked_until' => ?string]
   */
  public static function fail(string $ip, ?string $user, string $reason): array
  {
    self::record($ip, $user, $reason);

    $failures = self::countRecentFailures($ip);
    $max = self::maxAttempts();
    $result = [
        'blocked' => false,
        'failures' => $failures,
        'remaining' => max(0, $max - $failures),
        'blocked_until' => null,
    ];

    if ($failures >= $max && !self::isWhitelisted($ip)) {
      $until = date('Y-m-d H:i:s', time() + self::blockHours() * 3600);
      $stmt = Database::connect()->prepare(
          'INSERT INTO ' . Tables::IP_BLOCKS . ' (ip, blocked_until, failed_count, created_at) VALUES (?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE blocked_until = VALUES(blocked_until),
                     failed_count = VALUES(failed_count), created_at = VALUES(created_at)'
      );
      $stmt->execute([$ip, $until, $failures, self::now()]);

      Logger::event('auth', [
          'event' => 'ip_blocked',
          'ip' => $ip,
          'user' => self::cleanUser($user),
          'failures' => $failures,
          'until' => $until,
      ]);

      $result['blocked'] = true;
      $result['remaining'] = 0;
      $result['blocked_until'] = $until;
    }

    return $result;
  }

  public static function success(string $ip, string $user): void
  {
    self::record($ip, $user, 'success');
  }

  /** Resultados que se guardan en la BD (los demas solo van a Logs/auth.log, que rota) */
  private const DB_RESULTS = ['success', 'wrong_password', 'unknown_user', 'inactive'];

  /**
   * Registra un intento en Logs/auth.log y, si es relevante, en la BD.
   * 'blocked' y 'bad_request' NO se guardan en la BD: un atacante que insiste
   * con la IP ya bloqueada o mandando basura no puede hacer crecer la tabla.
   * Asi cada IP aporta como maximo LOGIN_MAX_ATTEMPTS filas por bloqueo.
   */
  public static function record(string $ip, ?string $user, string $result): void
  {
    $user = self::cleanUser($user);
    $ua = mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255);

    if (in_array($result, self::DB_RESULTS, true)) {
      try {
        $stmt = Database::connect()->prepare(
            'INSERT INTO ' . Tables::LOGIN_ATTEMPTS . ' (ip, username, result, user_agent, request_id, created_at)
                     VALUES (?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$ip, $user, $result, $ua, $_SERVER['REQUEST_ID'] ?? null, self::now()]);
      } catch (\Throwable $e) {
        Logger::write('error', 'LoginGuard::record ' . $e->getMessage());
      }
    }

    Logger::event('auth', [
        'event' => 'login',
        'result' => $result,
        'ip' => $ip,
        'user' => $user,
        'ua' => $ua,
    ]);

    self::maybeCleanup();
  }

  /** Fallos de la IP dentro de la ventana y posteriores a su ultimo login correcto */
  private static function countRecentFailures(string $ip): int
  {
    $since = date('Y-m-d H:i:s', time() - self::windowMinutes() * 60);
    $in = implode(',', array_fill(0, count(self::FAIL_RESULTS), '?'));
    $stmt = Database::connect()->prepare(
        "SELECT COUNT(*) FROM " . Tables::LOGIN_ATTEMPTS . "
             WHERE ip = ? AND created_at >= ? AND result IN ($in)
               AND id > COALESCE((SELECT MAX(s.id) FROM " . Tables::LOGIN_ATTEMPTS . " s WHERE s.ip = ? AND s.result = 'success'), 0)"
    );
    $stmt->execute(array_merge([$ip, $since], self::FAIL_RESULTS, [$ip]));
    return (int)$stmt->fetchColumn();
  }

  /**
   * Limpieza automatica: se ejecuta en LOGIN_CLEANUP_PERCENT % de los intentos
   * (correctos, fallidos o bloqueados), asi que tambien corre durante un ataque.
   */
  private static function maybeCleanup(): void
  {
    $percent = max(0, min(100, (int)($_ENV['LOGIN_CLEANUP_PERCENT'] ?? App::LOGIN_CLEANUP_PERCENT)));
    if ($percent === 0 || random_int(1, 100) > $percent) {
      return;
    }
    self::cleanup();
  }

  /**
   * Borra en lotes (no bloquea la tabla mucho tiempo):
   *  1. Bloqueos vencidos.
   *  2. Intentos con mas de LOGIN_HISTORY_DAYS dias.
   *  3. Si aun hay mas de LOGIN_HISTORY_MAX_ROWS filas, las mas antiguas.
   * Devuelve cuantas filas se borraron. Se puede llamar desde cron (Scripts/cleanup_security.php).
   */
  public static function cleanup(int $maxBatches = 5): int
  {
    $batch = 5000;
    $deleted = 0;
    try {
      $db = Database::connect();

      $stmt = $db->prepare('DELETE FROM ' . Tables::IP_BLOCKS . ' WHERE blocked_until < ?');
      $stmt->execute([self::now()]);
      $deleted += $stmt->rowCount();

      $days = max(1, (int)($_ENV['LOGIN_HISTORY_DAYS'] ?? App::LOGIN_HISTORY_DAYS));
      $limitDate = date('Y-m-d H:i:s', time() - $days * 86400);
      $stmt = $db->prepare("DELETE FROM " . Tables::LOGIN_ATTEMPTS . " WHERE created_at < ? ORDER BY id LIMIT $batch");
      for ($i = 0; $i < $maxBatches; $i++) {
        $stmt->execute([$limitDate]);
        $deleted += $stmt->rowCount();
        if ($stmt->rowCount() < $batch) {
          break;
        }
      }

      $maxRows = max(1000, (int)($_ENV['LOGIN_HISTORY_MAX_ROWS'] ?? App::LOGIN_HISTORY_MAX_ROWS));
      $cutoff = $db->query("SELECT id FROM " . Tables::LOGIN_ATTEMPTS . " ORDER BY id DESC LIMIT 1 OFFSET $maxRows")->fetchColumn();
      if ($cutoff !== false) {
        $stmt = $db->prepare("DELETE FROM " . Tables::LOGIN_ATTEMPTS . " WHERE id <= ? ORDER BY id LIMIT $batch");
        for ($i = 0; $i < $maxBatches; $i++) {
          $stmt->execute([(int)$cutoff]);
          $deleted += $stmt->rowCount();
          if ($stmt->rowCount() < $batch) {
            break;
          }
        }
      }

      if ($deleted > 0) {
        Logger::event('auth', ['event' => 'cleanup', 'deleted_rows' => $deleted]);
      }
    } catch (\Throwable $e) {
      Logger::write('error', 'LoginGuard::cleanup ' . $e->getMessage());
    }
    return $deleted;
  }

  private static function cleanUser(?string $user): ?string
  {
    if ($user === null) {
      return null;
    }
    $user = preg_replace('/[\x00-\x1F\x7F]/u', '', $user);
    return mb_substr((string)$user, 0, 100);
  }

  private static function now(): string
  {
    return date('Y-m-d H:i:s');
  }
}
