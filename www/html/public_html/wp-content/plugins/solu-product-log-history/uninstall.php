<?php
/**
 * Desinstalación (Plugins → Borrar).
 *
 * IMPORTANTE: cuando WordPress ejecuta este archivo, el archivo principal del
 * plugin NO está cargado, así que no existen sus constantes ni clases.
 * Por eso aquí todo se escribe "a mano" (nombre de tabla y de opciones).
 *
 * Qué borra:
 *   - Tabla wp_solu_product_log_history
 *   - Opciones solu_plh_* (ajustes, versión, contraseña interna, auditoría)
 *   - Opción de pantalla de cada usuario
 *   - Tarea cron de limpieza
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

$solu_plh_table = $wpdb->prefix . 'solu_product_log_history';
$wpdb->query( "DROP TABLE IF EXISTS {$solu_plh_table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

delete_option( 'solu_plh_settings' );
delete_option( 'solu_plh_db_version' );
delete_option( 'solu_plh_delete_pass' );
delete_option( 'solu_plh_delete_log' );
delete_metadata( 'user', 0, 'solu_plh_per_page', '', true );

wp_clear_scheduled_hook( 'solu_plh_daily_purge' );

// Marca temporal de productos creados por autoguardado.
delete_post_meta_by_key( '_solu_plh_pending_create' );
