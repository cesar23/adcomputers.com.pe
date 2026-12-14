<?php
/**
 * Plugin Name:       Solu Product Log History
 * Description:       Historial de cambios de productos WooCommerce: quién cambió qué, cuándo, desde dónde y cuál era el valor anterior.
 * Version:           2.1.3
 * Author:            César Auris [perucaos@gmail.com]
 * Text Domain:       solu-product-log-history
 * Domain Path:       /languages
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 *
 * ---------------------------------------------------------------------------
 * ARCHIVO PRINCIPAL (bootstrap)
 * ---------------------------------------------------------------------------
 * Este archivo solo hace 4 cosas:
 *   1. Define las constantes del plugin (rutas, versión, nombre de tabla).
 *   2. Carga las clases de /includes.
 *   3. Registra los hooks de activación / desactivación.
 *   4. Arranca el plugin cuando WordPress termina de cargar los plugins.
 *
 * Toda la lógica vive en las clases. Ver DESARROLLO.md para el mapa completo.
 *
 * @package SoluProductLogHistory
 */

// Evita que el archivo se ejecute fuera de WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/*
 * Constantes.
 * El nombre de la tabla NO se guarda con prefijo en una constante porque
 * $wpdb->prefix puede cambiar (multisitio). Se usa Solu_PLH_Installer::table_name().
 */
define( 'SOLU_PLH_VERSION', '2.1.3' );          // Versión del código.
define( 'SOLU_PLH_DB_VERSION', '2.1.0' );       // Versión de instalación (sube si cambia la tabla o lo que siembra activate()).
define( 'SOLU_PLH_FILE', __FILE__ );
define( 'SOLU_PLH_PATH', plugin_dir_path( __FILE__ ) );
define( 'SOLU_PLH_URL', plugin_dir_url( __FILE__ ) );
define( 'SOLU_PLH_TABLE', 'solu_product_log_history' ); // Sin prefijo: queda wp_solu_product_log_history.
define( 'SOLU_PLH_SLUG', 'solu-product-log-history' );  // Slug de la página de admin.

// Pon esto en true (o defínelo en wp-config.php) para escribir trazas en debug.log.
if ( ! defined( 'SOLU_PLH_DEBUG' ) ) {
	define( 'SOLU_PLH_DEBUG', false );
}

/*
 * Carga de clases. Orden: primero las que no dependen de nada.
 */
require_once SOLU_PLH_PATH . 'includes/class-plh-logger.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-settings.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-installer.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-repository.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-formatter.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-tracker.php';
require_once SOLU_PLH_PATH . 'includes/class-plh-plugin.php';

/*
 * Activación: crea la tabla, siembra ajustes y contraseña interna, y programa el cron de limpieza.
 * Desactivación: solo quita el cron (los datos se conservan; se borran en uninstall.php).
 */
register_activation_hook( __FILE__, array( 'Solu_PLH_Installer', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Solu_PLH_Installer', 'deactivate' ) );

/*
 * Declarar compatibilidad con HPOS (tablas de pedidos de WooCommerce).
 * El plugin no lee ni escribe pedidos directamente, así que es compatible.
 */
add_action(
	'before_woocommerce_init',
	function () {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\FeaturesUtil' ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', SOLU_PLH_FILE, true );
		}
	}
);

/*
 * Arranque. Se espera a 'plugins_loaded' para saber si WooCommerce está activo.
 */
add_action( 'plugins_loaded', array( 'Solu_PLH_Plugin', 'instance' ) );
