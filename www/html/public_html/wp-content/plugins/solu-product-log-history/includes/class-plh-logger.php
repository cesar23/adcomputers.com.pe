<?php
/**
 * Logger de depuración.
 *
 * No se usa ninguna tabla de depuración: las trazas van al debug.log de
 * WordPress y solo si SOLU_PLH_DEBUG está en true.
 *
 * Uso:
 *   Solu_PLH_Logger::debug( 'mensaje', $datos_opcionales );
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Logger {

	/**
	 * Escribe una línea en debug.log si el modo depuración está activo.
	 *
	 * @param string $message Texto descriptivo.
	 * @param mixed  $context Datos extra (se convierten a JSON).
	 */
	public static function debug( $message, $context = null ) {
		if ( ! SOLU_PLH_DEBUG ) {
			return;
		}
		$line = '[solu-plh] ' . $message;
		if ( null !== $context ) {
			$line .= ' ' . wp_json_encode( $context );
		}
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		error_log( $line );
	}

	/**
	 * Registra errores de base de datos siempre (aunque el debug esté apagado),
	 * porque un error de inserción significa que se perdió un registro del historial.
	 *
	 * @param string $where Dónde ocurrió.
	 */
	public static function db_error( $where ) {
		global $wpdb;
		if ( $wpdb->last_error ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
			error_log( '[solu-plh] Error BD en ' . $where . ': ' . $wpdb->last_error );
		}
	}
}
