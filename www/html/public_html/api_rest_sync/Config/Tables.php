<?php

namespace Config;

/**
 * Nombres de todas las tablas que usa la API.
 *
 * Uso:  Tables::USERS
 *
 * OJO: cambiar un nombre aqui NO renombra la tabla en la base de datos.
 * Hay que ejecutar tambien: RENAME TABLE `anterior` TO `nuevo`;
 */
final class Tables
{
	// ========================================================
	// ---------- Tablas propias de la API ----------
	// ========================================================
	private const PREFIX = 'solu_async_api_';

	public const USERS          = self::PREFIX . 'users_auth';
	public const LOGIN_ATTEMPTS = self::PREFIX . 'login_attempts';
	public const IP_BLOCKS      = self::PREFIX . 'ip_blocks';

	// ========================================================
	// ---------- Tablas de WordPress / WooCommerce ----------
	// ========================================================
	// El prefijo viene de DB_PREFIX en el .env (por defecto "wp_"). Ver Config.php.
	public const WP_PREFIX         = __DB_PREFIX__;

	public const WP_POSTS          = self::WP_PREFIX . 'posts';
	public const WP_POSTMETA       = self::WP_PREFIX . 'postmeta';
	public const WP_OPTIONS        = self::WP_PREFIX . 'options';
	public const WP_PRODUCT_LOOKUP = self::WP_PREFIX . 'wc_product_meta_lookup';

	// ---------- Tablas de los plugins Solu ----------
	public const WP_CURRENCIES      = self::WP_PREFIX . 'solu_currencies_exchange';
	public const WP_PRODUCT_HISTORY = self::WP_PREFIX . 'solu_product_log_history';
}
