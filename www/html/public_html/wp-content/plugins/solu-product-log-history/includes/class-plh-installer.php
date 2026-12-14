<?php
/**
 * Instalador: crea/actualiza la tabla, siembra ajustes y la contraseña interna.
 *
 * Tabla: {prefijo}solu_product_log_history  (ej. wp_solu_product_log_history)
 *
 * Diseño de la tabla — UNA fila por "evento" (un guardado de un producto):
 *   - Los datos del producto (ID, SKU, nombre) se copian en la fila para que el
 *     historial siga legible aunque el producto se borre o se renombre.
 *   - Los cambios van en `changes` (JSON) con la forma:
 *         { "regular_price": { "before": "899", "after": "849" }, ... }
 *   - `fields_changed` repite las claves separadas por coma ("regular_price,stock_quantity")
 *     para poder filtrar por campo con FIND_IN_SET sin decodificar JSON.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Installer {

	/** Opción donde se guarda la versión del esquema instalada. */
	const DB_VERSION_OPTION = 'solu_plh_db_version';

	/** Nombre del evento cron de limpieza diaria. */
	const CRON_HOOK = 'solu_plh_daily_purge';

	/**
	 * Nombre completo de la tabla con prefijo.
	 *
	 * @return string
	 */
	public static function table_name() {
		global $wpdb;
		return $wpdb->prefix . SOLU_PLH_TABLE;
	}

	/**
	 * Hook de activación.
	 */
	public static function activate() {
		self::create_table();
		self::maybe_seed_settings();
		Solu_PLH_Settings::maybe_seed_password();

		// Programar limpieza diaria (si no existe ya).
		if ( ! wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Hook de desactivación. NO borra datos (eso es en uninstall.php).
	 */
	public static function deactivate() {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Si se actualizó el plugin sin reactivarlo (subiendo archivos por FTP),
	 * la versión del esquema guardada no coincide → se vuelve a ejecutar la activación.
	 * Se llama en 'admin_init'.
	 */
	public static function maybe_upgrade() {
		if ( get_option( self::DB_VERSION_OPTION ) !== SOLU_PLH_DB_VERSION ) {
			self::activate();
		}
	}

	/**
	 * Crea o actualiza la tabla con dbDelta().
	 *
	 * dbDelta es exigente con el formato: cada columna en su línea, DOS espacios
	 * después de PRIMARY KEY, y KEY en lugar de INDEX. No cambiar el formato.
	 * Se usa LONGTEXT en lugar de JSON para compatibilidad con MySQL/MariaDB antiguos.
	 */
	public static function create_table() {
		global $wpdb;

		$table           = self::table_name();
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  product_id bigint(20) unsigned NOT NULL DEFAULT 0,
  parent_id bigint(20) unsigned NOT NULL DEFAULT 0,
  product_type varchar(30) NOT NULL DEFAULT '',
  product_sku varchar(100) NOT NULL DEFAULT '',
  product_name varchar(255) NOT NULL DEFAULT '',
  product_url text NULL,
  user_id bigint(20) unsigned NOT NULL DEFAULT 0,
  user_login varchar(60) NOT NULL DEFAULT '',
  user_display varchar(250) NOT NULL DEFAULT '',
  action varchar(20) NOT NULL DEFAULT 'updated',
  source varchar(30) NOT NULL DEFAULT '',
  source_ref varchar(100) NOT NULL DEFAULT '',
  fields_changed text NULL,
  changes longtext NULL,
  ip_address varchar(45) NOT NULL DEFAULT '',
  created_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
  PRIMARY KEY  (id),
  KEY product_id (product_id),
  KEY parent_id (parent_id),
  KEY product_sku (product_sku),
  KEY user_id (user_id),
  KEY action (action),
  KEY created_at (created_at)
) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		Solu_PLH_Logger::db_error( 'create_table' );

		update_option( self::DB_VERSION_OPTION, SOLU_PLH_DB_VERSION );
	}

	/**
	 * Primera instalación: si no hay ajustes guardados, se precarga la lista de
	 * correos con acceso. Se puede cambiar en Ajustes.
	 */
	private static function maybe_seed_settings() {
		if ( false !== get_option( Solu_PLH_Settings::OPTION, false ) ) {
			return;
		}
		$defaults                   = Solu_PLH_Settings::defaults();
		$defaults['allowed_emails'] = array(
			'perucaos@gmail.com',
			'editor2@solucionesssystem.com',
			'juan@gmail.com',
			'ventas@pcbyte.com.pe',
		);
		Solu_PLH_Settings::save( $defaults );
	}
}
