<?php

namespace Libs;

use Config\Database;
use PDO;

/**
 * ProductHistory — registra en el historial del plugin "Solu Product Log History"
 * los cambios que hace esta API.
 *
 * ¿Por qué hace falta?
 *   Esta API actualiza la base de datos con SQL directo (PDO) sin cargar WordPress,
 *   así que los hooks del plugin NO se ejecutan. Esta clase escribe directamente
 *   en la tabla del plugin con el mismo formato que usa el plugin.
 *
 * Reglas:
 *   - Solo registra si existe la tabla {prefijo}solu_product_log_history.
 *     Si no existe, no hace nada (y lo anota UNA vez por petición en el log).
 *   - NUNCA lanza excepciones: si algo falla aquí, la sincronización sigue igual.
 *   - Compara una "foto" ANTES y DESPUÉS del update; guarda solo lo que cambió.
 *   - Deja una línea de referencia en Logs/history_AAAA.log con el ID del registro.
 *
 * Uso en un método del modelo (3 líneas):
 *
 *   $antes = ProductHistory::snapshot($id_product);            // 1. foto antes
 *   try {
 *       ... UPDATE ...
 *   } catch (...) {
 *       ...
 *   } finally {
 *       ProductHistory::record($id_product, $cod_prod, $antes); // 2. comparar y guardar
 *   }
 *
 * Prefijo de tablas: variable DB_PREFIX del .env (por defecto "wp_").
 */
class ProductHistory
{
    /** Campos que se comparan: clave del plugin => meta_key de WordPress. */
    private const META_FIELDS = [
        'sku'            => '_sku',
        'regular_price'  => '_regular_price',
        'sale_price'     => '_sale_price',
        'stock_quantity' => '_stock',
        'stock_status'   => '_stock_status',
    ];

    /** null = no comprobado todavía; true/false = resultado (caché por petición). */
    private static $enabled = null;

    /** URL del sitio (opción "home"), caché por petición. */
    private static $homeUrl = null;

    /** Prefijo de tablas de WordPress. */
    public static function prefix(): string
    {
        return $_ENV['DB_PREFIX'] ?? 'wp_';
    }

    /** Nombre de la tabla del historial. */
    public static function table(): string
    {
        return self::prefix() . 'solu_product_log_history';
    }

    /**
     * ¿Existe la tabla del historial? Se consulta una sola vez por petición.
     */
    public static function isEnabled(): bool
    {
        if (self::$enabled === null) {
            try {
                $stmt = Database::connect()->prepare('SHOW TABLES LIKE ?');
                $stmt->execute([self::table()]);
                self::$enabled = ($stmt->fetchColumn() === self::table());

                if (!self::$enabled) {
                    self::log('Tabla ' . self::table() . ' no existe: no se registra historial en esta petición.');
                }
            } catch (\Throwable $e) {
                self::$enabled = false;
                self::log('ERROR comprobando tabla: ' . $e->getMessage());
            }
        }
        return self::$enabled;
    }

    /**
     * "Foto" del producto: nombre, SKU, precios y stock.
     *
     * @param int|string $postId ID del producto.
     * @return array|null null si la tabla no existe o el producto no se encuentra.
     */
    public static function snapshot($postId): ?array
    {
        if (!self::isEnabled()) {
            return null;
        }
        try {
            $db = Database::connect();
            $p  = self::prefix();

            $stmt = $db->prepare("SELECT ID, post_title, post_type, post_parent FROM {$p}posts WHERE ID = ?");
            $stmt->execute([(int)$postId]);
            $post = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$post) {
                return null;
            }

            $keys = array_values(self::META_FIELDS);
            $in   = implode(',', array_fill(0, count($keys), '?'));
            $stmt = $db->prepare("SELECT meta_key, meta_value FROM {$p}postmeta WHERE post_id = ? AND meta_key IN ($in)");
            $stmt->execute(array_merge([(int)$postId], $keys));
            $meta = $stmt->fetchAll(PDO::FETCH_KEY_PAIR);

            $snap = [
                '_post' => $post,
                'name'  => (string)$post['post_title'],
            ];
            foreach (self::META_FIELDS as $field => $metaKey) {
                $snap[$field] = self::normalize($field, $meta[$metaKey] ?? '');
            }
            return $snap;
        } catch (\Throwable $e) {
            self::log("ERROR snapshot post_id={$postId}: " . $e->getMessage());
            return null;
        }
    }

    /**
     * Compara la foto "antes" con el estado actual y guarda un registro si hubo cambios.
     *
     * @param int|string $postId  ID del producto.
     * @param string     $codProd Código del producto en el sistema (cod_prod).
     * @param array|null $before  Resultado de snapshot() tomado antes del update.
     * @return int ID del registro creado (0 si no se registró nada).
     */
    public static function record($postId, $codProd, ?array $before): int
    {
        if ($before === null) {
            return 0; // Tabla inexistente o producto no encontrado.
        }
        try {
            $after = self::snapshot($postId);
            if ($after === null) {
                return 0;
            }

            // Solo los campos que cambiaron.
            $changes = [];
            foreach (array_merge(['name'], array_keys(self::META_FIELDS)) as $field) {
                if ((string)$before[$field] !== (string)$after[$field]) {
                    $changes[$field] = ['before' => $before[$field], 'after' => $after[$field]];
                }
            }
            if (!$changes) {
                return 0; // Se envió el mismo valor que ya tenía.
            }

            $post     = $after['_post'];
            $parentId = ($post['post_type'] === 'product_variation') ? (int)$post['post_parent'] : 0;
            $endpoint = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: ''; // Sin ?token=
            $apiUser  = self::apiUser();

            $row = [
                'product_id'     => (int)$postId,
                'parent_id'      => $parentId,
                'product_type'   => $parentId ? 'variation' : '',
                'product_sku'    => mb_substr((string)$after['sku'], 0, 100),
                'product_name'   => mb_substr((string)$after['name'], 0, 255),
                'product_url'    => self::homeUrl() . '/?p=' . ($parentId ?: (int)$postId),
                'user_id'        => 0, // No es un usuario de WordPress.
                'user_login'     => mb_substr($apiUser, 0, 60),
                'user_display'   => mb_substr('API: ' . $apiUser, 0, 250),
                'action'         => 'updated',
                'source'         => 'api_sync',
                'source_ref'     => mb_substr($endpoint . ($codProd !== '' ? " cod:{$codProd}" : ''), 0, 100),
                'fields_changed' => implode(',', array_keys($changes)),
                'changes'        => json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'ip_address'     => substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45),
                'created_at'     => date('Y-m-d H:i:s'), // Zona horaria de Config.php (America/Lima).
            ];

            $cols = implode(',', array_keys($row));
            $ph   = implode(',', array_fill(0, count($row), '?'));
            $db   = Database::connect();
            $db->prepare('INSERT INTO ' . self::table() . " ($cols) VALUES ($ph)")->execute(array_values($row));
            $id = (int)$db->lastInsertId();

            // Línea de referencia: qué registro se creó y qué cambió.
            $detail = [];
            foreach ($changes as $f => $c) {
                $detail[] = "{$f}: '{$c['before']}' -> '{$c['after']}'";
            }
            self::log("Registro #{$id} | post_id={$postId} sku={$row['product_sku']} cod={$codProd} | {$endpoint} | " . implode('; ', $detail));

            return $id;
        } catch (\Throwable $e) {
            self::log("ERROR record post_id={$postId}: " . $e->getMessage());
            return 0;
        }
    }

    /**
     * Normaliza igual que el plugin para que no haya "falsos cambios"
     * ('44.00' y '44' son el mismo precio; '12.0' y '12' el mismo stock).
     */
    private static function normalize(string $field, $value): string
    {
        $value = trim((string)$value);
        if ($value === '') {
            return '';
        }
        if (in_array($field, ['regular_price', 'sale_price'], true) && is_numeric($value)) {
            return strpos($value, '.') !== false ? rtrim(rtrim($value, '0'), '.') : $value;
        }
        if ($field === 'stock_quantity' && is_numeric($value)) {
            return (string)(int)round((float)$value);
        }
        return $value;
    }

    /** Usuario de la API (del token JWT); "api_rest_sync" si no se puede leer. */
    private static function apiUser(): string
    {
        try {
            $u = (new AuthJWT())->user();
            return !empty($u->user) ? (string)$u->user : 'api_rest_sync';
        } catch (\Throwable $e) {
            return 'api_rest_sync';
        }
    }

    /** URL del sitio desde la opción "home" de WordPress. */
    private static function homeUrl(): string
    {
        if (self::$homeUrl === null) {
            try {
                $stmt = Database::connect()->prepare('SELECT option_value FROM ' . self::prefix() . "options WHERE option_name = 'home'");
                $stmt->execute();
                self::$homeUrl = rtrim((string)$stmt->fetchColumn(), '/');
            } catch (\Throwable $e) {
                self::$homeUrl = '';
            }
        }
        return self::$homeUrl;
    }

    /** Escribe en Logs/history_AAAA.log (sin la URL, para no guardar el token). */
    private static function log(string $text): void
    {
        try {
            $log = new Solulog('history_' . date('Y') . '.log', SYSTEM_PATH . '/Logs/');
            $log->LogInfoSimple('[historial] ' . $text);
        } catch (\Throwable $e) {
            // Nunca interrumpir la API por el log.
        }
    }
}
