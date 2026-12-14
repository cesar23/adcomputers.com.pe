<?php
/**
 * Clase principal (singleton). Conecta todas las piezas.
 *
 * Flujo de arranque:
 *   plugins_loaded → Solu_PLH_Plugin::instance()
 *       ├── ¿WooCommerce activo? No → aviso y salir.
 *       ├── Solu_PLH_Tracker::init()      (captura, en admin Y en frontend/REST/cron)
 *       ├── cron diario de limpieza
 *       └── si is_admin(): carga las clases de /includes/admin
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Solu_PLH_Plugin {

	/** @var Solu_PLH_Plugin|null */
	private static $instance = null;

	/**
	 * Devuelve la instancia única.
	 *
	 * @return Solu_PLH_Plugin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/** Constructor privado (singleton). */
	private function __construct() {
		load_plugin_textdomain( 'solu-product-log-history', false, dirname( plugin_basename( SOLU_PLH_FILE ) ) . '/languages' );

		if ( ! class_exists( 'WooCommerce' ) ) {
			add_action( 'admin_notices', array( $this, 'notice_missing_woocommerce' ) );
			return;
		}

		// La captura corre en TODAS las peticiones (admin, REST, cron, checkout).
		Solu_PLH_Tracker::init();

		// Limpieza automática según "Días de retención".
		add_action( Solu_PLH_Installer::CRON_HOOK, array( $this, 'run_purge' ) );

		if ( is_admin() ) {
			add_action( 'admin_init', array( 'Solu_PLH_Installer', 'maybe_upgrade' ) );

			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-list-table.php';
			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-admin.php';
			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-metabox.php';
			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-settings-page.php';
			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-export.php';
			require_once SOLU_PLH_PATH . 'includes/admin/class-plh-delete-page.php';

			new Solu_PLH_Admin();
			new Solu_PLH_Metabox();
			new Solu_PLH_Settings_Page();
			new Solu_PLH_Export();
			new Solu_PLH_Delete_Page();
		}
	}

	/** Aviso si WooCommerce no está activo. */
	public function notice_missing_woocommerce() {
		echo '<div class="notice notice-error"><p><strong>Solu Product Log History</strong> ';
		esc_html_e( 'requiere que WooCommerce esté activado.', 'solu-product-log-history' );
		echo '</p></div>';
	}

	/** Tarea diaria: borra registros más antiguos que los días configurados. */
	public function run_purge() {
		$days = (int) Solu_PLH_Settings::get( 'retention_days' );
		if ( $days > 0 ) {
			$deleted = Solu_PLH_Repository::purge_older_than( $days );
			Solu_PLH_Logger::debug( 'Purga diaria', array( 'deleted' => $deleted ) );
			if ( $deleted ) {
				/* translators: %d: días */
				Solu_PLH_Repository::audit( sprintf( __( 'Retención automática (más de %d días)', 'solu-product-log-history' ), $days ), $deleted );
			}
		}
	}
}
