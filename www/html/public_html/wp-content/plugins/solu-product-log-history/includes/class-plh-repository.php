<?php
/**
 * Repositorio: ÚNICO lugar que lee y escribe la tabla del historial.
 *
 * Si algún día se cambia la estructura de la tabla, solo hay que tocar
 * este archivo y el instalador. Todas las consultas usan $wpdb->prepare().
 *
 * Filtros aceptados por query() / count() / build_where():
 *   user_id    int     Usuario que hizo el cambio.
 *   action     string  created | updated | trashed | restored | deleted
 *   source     string  editor | quick_edit | bulk_edit | rest_api | import | order | ...
 *   field      string  Clave de campo (ej. regular_price) → FIND_IN_SET en fields_changed.
 *   product_id int     Producto o su padre (incluye variaciones del producto).
 *   search     string  Busca por ID exacto, SKU o nombre.
 *   date_from  string  Y-m-d
 *   date_to    string  Y-m-d
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Repository {

	/** Opción con la auditoría de borrados (no se borra al vaciar la tabla). */
	const AUDIT_OPTION = 'solu_plh_delete_log';

	/** Entradas de auditoría que se conservan. */
	const AUDIT_MAX = 30;

	/**
	 * Anota un borrado (o un intento fallido) en la auditoría.
	 * Se guardan los últimos AUDIT_MAX en la opción `solu_plh_delete_log`.
	 *
	 * @param string $what  Qué se borró (texto legible).
	 * @param int    $count Registros borrados.
	 */
	public static function audit( $what, $count ) {
		$user  = wp_get_current_user();
		$audit = (array) get_option( self::AUDIT_OPTION, array() );
		$ip    = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		array_unshift(
			$audit,
			array(
				'date'  => current_time( 'mysql' ),
				'user'  => ( $user && $user->exists() ) ? $user->user_login : __( 'Sistema', 'solu-product-log-history' ),
				'what'  => (string) $what,
				'count' => (int) $count,
				'ip'    => (string) apply_filters( 'solu_plh_ip_address', $ip ),
			)
		);
		update_option( self::AUDIT_OPTION, array_slice( $audit, 0, self::AUDIT_MAX ), false );
	}

	/**
	 * Inserta un evento en el historial.
	 *
	 * @param array $row Columnas de la tabla (ver Solu_PLH_Installer::create_table()).
	 * @return int ID insertado (0 si falló).
	 */
	public static function insert( array $row ) {
		global $wpdb;

		$defaults = array(
			'product_id'     => 0,
			'parent_id'      => 0,
			'product_type'   => '',
			'product_sku'    => '',
			'product_name'   => '',
			'product_url'    => '',
			'user_id'        => 0,
			'user_login'     => '',
			'user_display'   => '',
			'action'         => 'updated',
			'source'         => '',
			'source_ref'     => '',
			'fields_changed' => '',
			'changes'        => '{}',
			'ip_address'     => '',
			'created_at'     => current_time( 'mysql' ),
		);
		$row = array_intersect_key( wp_parse_args( $row, $defaults ), $defaults );

		// Recortes de seguridad para no romper el insert por longitud.
		$row['product_name'] = mb_substr( (string) $row['product_name'], 0, 255 );
		$row['product_sku']  = mb_substr( (string) $row['product_sku'], 0, 100 );
		$row['source_ref']   = mb_substr( (string) $row['source_ref'], 0, 100 );

		$formats = array( '%d', '%d', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s' );

		$ok = $wpdb->insert( Solu_PLH_Installer::table_name(), $row, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		Solu_PLH_Logger::db_error( 'insert' );

		return $ok ? (int) $wpdb->insert_id : 0;
	}

	/**
	 * Arma el WHERE a partir de los filtros. Devuelve SQL ya preparado.
	 *
	 * @param array $f Filtros.
	 * @return string
	 */
	private static function build_where( array $f ) {
		global $wpdb;
		$where = array( '1=1' );

		if ( ! empty( $f['user_id'] ) ) {
			$where[] = $wpdb->prepare( 'user_id = %d', $f['user_id'] );
		}
		if ( ! empty( $f['action'] ) ) {
			$where[] = $wpdb->prepare( 'action = %s', $f['action'] );
		}
		if ( ! empty( $f['source'] ) ) {
			$where[] = $wpdb->prepare( 'source = %s', $f['source'] );
		}
		if ( ! empty( $f['field'] ) ) {
			$where[] = $wpdb->prepare( 'FIND_IN_SET(%s, fields_changed)', $f['field'] );
		}
		if ( ! empty( $f['product_id'] ) ) {
			// Un producto variable incluye el historial de sus variaciones.
			$where[] = $wpdb->prepare( '(product_id = %d OR parent_id = %d)', $f['product_id'], $f['product_id'] );
		}
		if ( isset( $f['search'] ) && '' !== trim( (string) $f['search'] ) ) {
			$s    = trim( (string) $f['search'] );
			$like = '%' . $wpdb->esc_like( $s ) . '%';
			if ( ctype_digit( $s ) ) {
				// Número → puede ser ID de producto o parte del SKU/nombre.
				$where[] = $wpdb->prepare( '(product_id = %d OR parent_id = %d OR product_sku LIKE %s OR product_name LIKE %s)', (int) $s, (int) $s, $like, $like );
			} else {
				$where[] = $wpdb->prepare( '(product_sku LIKE %s OR product_name LIKE %s)', $like, $like );
			}
		}
		if ( ! empty( $f['date_from'] ) ) {
			$where[] = $wpdb->prepare( 'created_at >= %s', $f['date_from'] . ' 00:00:00' );
		}
		if ( ! empty( $f['date_to'] ) ) {
			$where[] = $wpdb->prepare( 'created_at <= %s', $f['date_to'] . ' 23:59:59' );
		}

		return implode( ' AND ', $where );
	}

	/**
	 * Lista paginada de eventos.
	 *
	 * @param array  $filters  Filtros.
	 * @param int    $per_page Por página.
	 * @param int    $page     Página (desde 1).
	 * @param string $orderby  Columna permitida.
	 * @param string $order    ASC|DESC.
	 * @return array<object>
	 */
	public static function query( array $filters, $per_page = 20, $page = 1, $orderby = 'id', $order = 'DESC' ) {
		global $wpdb;

		// Lista blanca de columnas ordenables (nunca interpolar lo que llega por GET).
		$allowed = array( 'id', 'created_at', 'product_id', 'product_sku', 'product_name', 'user_login', 'action' );
		$orderby = in_array( $orderby, $allowed, true ) ? $orderby : 'id';
		$order   = 'ASC' === strtoupper( $order ) ? 'ASC' : 'DESC';

		$table  = Solu_PLH_Installer::table_name();
		$where  = self::build_where( $filters );
		$offset = max( 0, ( (int) $page - 1 ) * (int) $per_page );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$where} ORDER BY {$orderby} {$order}, id DESC LIMIT %d OFFSET %d", $per_page, $offset ) );
	}

	/**
	 * Total de registros con los filtros dados.
	 *
	 * @param array $filters Filtros.
	 * @return int
	 */
	public static function count( array $filters ) {
		global $wpdb;
		$table = Solu_PLH_Installer::table_name();
		$where = self::build_where( $filters );
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE {$where}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Últimos eventos de un producto (para el metabox).
	 *
	 * @param int $product_id ID.
	 * @param int $limit      Cantidad.
	 * @return array<object>
	 */
	public static function latest_for_product( $product_id, $limit = 5 ) {
		return self::query( array( 'product_id' => (int) $product_id ), $limit, 1 );
	}

	/**
	 * Usuarios que aparecen en el historial (para el filtro de usuario).
	 * Mejor que listar solo administradores: incluye gestores de tienda, editores, etc.
	 *
	 * @return array<object> {user_id, user_login, user_display}
	 */
	public static function distinct_users() {
		global $wpdb;
		$table = Solu_PLH_Installer::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT user_id, MAX(user_login) AS user_login, MAX(user_display) AS user_display FROM {$table} GROUP BY user_id ORDER BY user_display ASC" );
	}

	/**
	 * Métricas para las tarjetas de resumen.
	 *
	 * @return array
	 */
	public static function summary() {
		global $wpdb;
		$table = Solu_PLH_Installer::table_name();
		$today = current_time( 'Y-m-d' ) . ' 00:00:00';
		$week  = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 7 * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'today'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s", $today ) ),
			'products' => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT product_id) FROM {$table} WHERE created_at >= %s", $week ) ),
			'prices'   => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND (FIND_IN_SET('regular_price', fields_changed) OR FIND_IN_SET('sale_price', fields_changed))", $week ) ),
			'users'    => (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(DISTINCT user_id) FROM {$table} WHERE created_at >= %s AND user_id > 0", $week ) ),
		);
		// phpcs:enable
	}

	/**
	 * Borra registros más antiguos que N días (lo usa el cron diario).
	 *
	 * @param int $days Días a conservar.
	 * @return int Filas borradas.
	 */
	public static function purge_older_than( $days ) {
		global $wpdb;
		$days = absint( $days );
		if ( ! $days ) {
			return 0;
		}
		$table  = Solu_PLH_Installer::table_name();
		$cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp
		return (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at < %s", $cutoff ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Meses que tienen registros, con su cantidad (para los selectores de borrado).
	 *
	 * @return array<object> { ym: '2026-11', total: 123 } del más reciente al más antiguo.
	 */
	public static function months() {
		global $wpdb;
		$table = Solu_PLH_Installer::table_name();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return $wpdb->get_results( "SELECT DATE_FORMAT(created_at, '%Y-%m') AS ym, COUNT(*) AS total FROM {$table} GROUP BY ym ORDER BY ym DESC" );
	}

	/**
	 * Convierte un rango de meses 'YYYY-MM' en límites de fecha:
	 *   desde = primer día del mes inicial 00:00:00
	 *   hasta = primer día del mes SIGUIENTE al final (límite exclusivo)
	 * Si vienen al revés (desde > hasta) se intercambian.
	 *
	 * @param string $from_ym Mes inicial.
	 * @param string $to_ym   Mes final.
	 * @return array|false [ desde, hasta_exclusivo ] o false si el formato es inválido.
	 */
	public static function month_bounds( $from_ym, $to_ym ) {
		$re = '/^\d{4}-(0[1-9]|1[0-2])$/';
		if ( ! preg_match( $re, (string) $from_ym ) || ! preg_match( $re, (string) $to_ym ) ) {
			return false;
		}
		if ( strcmp( $from_ym, $to_ym ) > 0 ) {
			list( $from_ym, $to_ym ) = array( $to_ym, $from_ym );
		}
		list( $y, $m ) = array_map( 'intval', explode( '-', $to_ym ) );
		$next          = 12 === $m ? sprintf( '%04d-01', $y + 1 ) : sprintf( '%04d-%02d', $y, $m + 1 );
		return array( $from_ym . '-01 00:00:00', $next . '-01 00:00:00' );
	}

	/**
	 * Cuenta los registros de un rango de meses (vista previa antes de borrar).
	 *
	 * @param string $from_ym Mes inicial 'YYYY-MM'.
	 * @param string $to_ym   Mes final 'YYYY-MM' (igual al inicial para un solo mes).
	 * @return int
	 */
	public static function count_months( $from_ym, $to_ym ) {
		global $wpdb;
		$b = self::month_bounds( $from_ym, $to_ym );
		if ( ! $b ) {
			return 0;
		}
		$table = Solu_PLH_Installer::table_name();
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE created_at >= %s AND created_at < %s", $b[0], $b[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}

	/**
	 * Borra los registros de un mes o de un rango de meses (ambos incluidos).
	 *
	 * @param string $from_ym Mes inicial 'YYYY-MM'.
	 * @param string $to_ym   Mes final 'YYYY-MM'.
	 * @return int|false Filas borradas, o false si el rango es inválido.
	 */
	public static function delete_months( $from_ym, $to_ym ) {
		global $wpdb;
		$b = self::month_bounds( $from_ym, $to_ym );
		if ( ! $b ) {
			return false;
		}
		$table   = Solu_PLH_Installer::table_name();
		$deleted = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE created_at >= %s AND created_at < %s", $b[0], $b[1] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		Solu_PLH_Logger::db_error( 'delete_months' );
		return (int) $deleted;
	}

	/**
	 * Vacía toda la tabla.
	 *
	 * @return int Filas que había antes de vaciar.
	 */
	public static function truncate() {
		global $wpdb;
		$table = Solu_PLH_Installer::table_name();
		$total = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( "TRUNCATE TABLE {$table}" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		Solu_PLH_Logger::db_error( 'truncate' );
		return $total;
	}
}
