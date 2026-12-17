<?php

namespace Libs;

/**
 * Obtiene la IP real del cliente de forma segura.
 *
 * Por defecto solo confia en REMOTE_ADDR. Las cabeceras X-Forwarded-For las
 * puede inventar cualquiera, asi que solo se leen si la peticion llega desde
 * un proxy listado en TRUSTED_PROXIES (.env), por ejemplo Cloudflare.
 *
 *   TRUSTED_PROXIES=10.0.0.1,173.245.48.0/20
 */
class ClientIp
{
    public static function get(): string
    {
        $remote = self::valid($_SERVER['REMOTE_ADDR'] ?? '') ?? '0.0.0.0';
        $trusted = self::envList('TRUSTED_PROXIES');

        if (empty($trusted) || !self::inList($remote, $trusted)) {
            return $remote;
        }

        // Recorrer X-Forwarded-For de derecha a izquierda y quedarse con la
        // primera IP que no sea un proxy de confianza.
        $xff = (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        $chain = array_reverse(array_map('trim', explode(',', $xff)));
        foreach ($chain as $candidate) {
            $ip = self::valid($candidate);
            if ($ip !== null && !self::inList($ip, $trusted)) {
                return $ip;
            }
        }
        return $remote;
    }

    /**
     * true si la IP esta en IP_BLACKLIST (.env).
     * Si tambien esta en LOGIN_IP_WHITELIST, manda la lista blanca: asi se puede
     * bloquear un rango completo y dejar pasar una IP concreta.
     */
    public static function isBlacklisted(string $ip): bool
    {
        return self::inList($ip, self::envList('IP_BLACKLIST'))
            && !self::inList($ip, self::envList('LOGIN_IP_WHITELIST'));
    }

    /** Lee una lista separada por comas desde .env */
    public static function envList(string $key): array
    {
        $raw = (string)($_ENV[$key] ?? '');
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }

    /** true si la IP coincide con alguna IP o rango CIDR de la lista */
    public static function inList(string $ip, array $list): bool
    {
        foreach ($list as $range) {
            if (self::inRange($ip, $range)) {
                return true;
            }
        }
        return false;
    }

    private static function valid(string $ip): ?string
    {
        $ip = trim($ip);
        return filter_var($ip, FILTER_VALIDATE_IP) !== false ? $ip : null;
    }

    private static function inRange(string $ip, string $range): bool
    {
        if (strpos($range, '/') === false) {
            return $ip === $range;
        }
        [$subnet, $bits] = explode('/', $range, 2);
        $ipBin = @inet_pton($ip);
        $subBin = @inet_pton($subnet);
        if ($ipBin === false || $subBin === false || strlen($ipBin) !== strlen($subBin)) {
            return false;
        }
        // Un rango mal escrito ("1.2.3.4/" o "/99") se ignora: antes podia coincidir con todas las IPs
        if (!ctype_digit($bits) || (int)$bits > strlen($ipBin) * 8) {
            return false;
        }
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;
        if (substr($ipBin, 0, $bytes) !== substr($subBin, 0, $bytes)) {
            return false;
        }
        if ($rest === 0) {
            return true;
        }
        $mask = chr((0xFF << (8 - $rest)) & 0xFF);
        return ($ipBin[$bytes] & $mask) === ($subBin[$bytes] & $mask);
    }
}
