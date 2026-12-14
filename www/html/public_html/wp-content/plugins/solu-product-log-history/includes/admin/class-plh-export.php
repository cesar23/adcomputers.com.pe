<?php
/**
 * Exportación a CSV.
 *
 * Exporta con los MISMOS filtros que se están viendo en pantalla.
 * Formato: UNA fila por cada campo cambiado (no por evento), porque así se
 * puede filtrar y ordenar en Excel por "Campo", "Antes" y "Después".
 *
 * Columnas:
 *   Registro | Fecha | ID producto | ID padre | SKU | Nombre | Usuario | Acción |
 *   Origen | Referencia | Campo | Antes | Después | IP
 *
 * El archivo lleva BOM UTF-8 y separador ";" para que Excel en español
 * muestre bien las tildes y separe columnas sin configurar nada.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Export {

	/** Registros leídos por lote (para no agotar memoria). */
	const BATCH = 500;

	/** Registra hooks. */
	public function __construct() {
		add_action( 'admin_post_solu_plh_export', array( $this, 'handle' ) );
	}

	/** Genera y descarga el CSV. */
	public function handle() {
		if ( ! Solu_PLH_Settings::user_can_manage() ) {
			wp_die( esc_html__( 'No tienes permiso.', 'solu-product-log-history' ), 403 );
		}
		check_admin_referer( 'solu_plh_export' );

		$filters   = Solu_PLH_Admin::current_filters();
		$separator = apply_filters( 'solu_plh_csv_separator', ';' );
		$filename  = 'historial-productos-' . current_time( 'Y-m-d-His' ) . '.csv';

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

		$out = fopen( 'php://output', 'w' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- BOM para Excel.

		fputcsv(
			$out,
			array(
				__( 'Registro', 'solu-product-log-history' ),
				__( 'Fecha', 'solu-product-log-history' ),
				__( 'ID producto', 'solu-product-log-history' ),
				__( 'ID padre', 'solu-product-log-history' ),
				__( 'SKU', 'solu-product-log-history' ),
				__( 'Nombre', 'solu-product-log-history' ),
				__( 'Usuario', 'solu-product-log-history' ),
				__( 'Acción', 'solu-product-log-history' ),
				__( 'Origen', 'solu-product-log-history' ),
				__( 'Referencia', 'solu-product-log-history' ),
				__( 'Campo', 'solu-product-log-history' ),
				__( 'Antes', 'solu-product-log-history' ),
				__( 'Después', 'solu-product-log-history' ),
				__( 'IP', 'solu-product-log-history' ),
			),
			$separator
		);

		$actions = Solu_PLH_Formatter::actions();
		$page    = 1;

		do {
			$rows = Solu_PLH_Repository::query( $filters, self::BATCH, $page, 'id', 'DESC' );

			foreach ( $rows as $r ) {
				$base = array(
					$r->id,
					$r->created_at,
					$r->product_id,
					$r->parent_id ? $r->parent_id : '',
					self::safe_cell( $r->product_sku ),
					self::safe_cell( $r->product_name ),
					$r->user_id ? $r->user_login : __( 'Sistema', 'solu-product-log-history' ),
					isset( $actions[ $r->action ] ) ? $actions[ $r->action ][0] : $r->action,
					Solu_PLH_Formatter::source_label( $r->source ),
					$r->source_ref,
				);

				$changes = json_decode( (string) $r->changes, true );
				if ( empty( $changes ) ) {
					fputcsv( $out, array_merge( $base, array( '', '', '', $r->ip_address ) ), $separator );
					continue;
				}
				foreach ( $changes as $key => $pair ) {
					fputcsv(
						$out,
						array_merge(
							$base,
							array(
								Solu_PLH_Formatter::field_label( $key ),
								self::safe_cell( Solu_PLH_Formatter::format_plain( $key, isset( $pair['before'] ) ? $pair['before'] : '' ) ),
								self::safe_cell( Solu_PLH_Formatter::format_plain( $key, isset( $pair['after'] ) ? $pair['after'] : '' ) ),
								$r->ip_address,
							)
						),
						$separator
					);
				}
			}
			$page++;
		} while ( count( $rows ) === self::BATCH );

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}

	/**
	 * Evita "inyección de fórmulas" en Excel: si una celda empieza con = + - @
	 * se le antepone un apóstrofo (un nombre de producto como "=HYPERLINK(...)" no se ejecuta).
	 *
	 * @param string $value Valor.
	 * @return string
	 */
	private static function safe_cell( $value ) {
		$value = (string) $value;
		if ( '' !== $value && in_array( $value[0], array( '=', '+', '-', '@' ), true ) && ! is_numeric( $value ) ) {
			return "'" . $value;
		}
		return $value;
	}
}
