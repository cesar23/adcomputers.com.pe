<?php
/**
 * Metabox "Historial de este producto" en la pantalla de edición del producto.
 *
 * Muestra los últimos 5 cambios (incluye los de sus variaciones) con un
 * enlace al historial completo filtrado por este producto.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Metabox {

	/** Cantidad de cambios que se muestran. */
	const LIMIT = 5;

	/** Registra hooks. */
	public function __construct() {
		add_action( 'add_meta_boxes_product', array( $this, 'register' ) );
	}

	/** Agrega el metabox en la barra lateral del producto. */
	public function register() {
		if ( ! Solu_PLH_Settings::user_can_view() ) {
			return;
		}
		add_meta_box( 'solu-plh-metabox', __( 'Historial de este producto', 'solu-product-log-history' ), array( $this, 'render' ), 'product', 'side', 'low' );
	}

	/**
	 * Contenido del metabox.
	 *
	 * @param WP_Post $post Producto.
	 */
	public function render( $post ) {
		$logs = Solu_PLH_Repository::latest_for_product( $post->ID, self::LIMIT );

		if ( ! $logs ) {
			echo '<p class="plh-muted">' . esc_html__( 'Todavía no hay cambios registrados.', 'solu-product-log-history' ) . '</p>';
			return;
		}

		echo '<ul class="plh-timeline">';
		foreach ( $logs as $log ) {
			$keys   = array_filter( explode( ',', (string) $log->fields_changed ) );
			$labels = array_map( array( 'Solu_PLH_Formatter', 'field_label' ), array_slice( $keys, 0, 3 ) );
			$text   = 'updated' === $log->action && $labels
				? implode( ', ', $labels ) . ( count( $keys ) > 3 ? ' +' . ( count( $keys ) - 3 ) : '' )
				: wp_strip_all_tags( Solu_PLH_Formatter::action_badge( $log->action ) );

			// Si el cambio es de una variación, se indica.
			if ( (int) $log->parent_id ) {
				$text = __( 'Variación', 'solu-product-log-history' ) . ' #' . (int) $log->product_id . ': ' . $text;
			}

			$who  = (int) $log->user_id ? ( $log->user_display ? $log->user_display : $log->user_login ) : __( 'Sistema', 'solu-product-log-history' );
			$when = sprintf(
				/* translators: %s: tiempo, ej. "2 horas" */
				__( 'hace %s', 'solu-product-log-history' ),
				human_time_diff( strtotime( get_gmt_from_date( $log->created_at ) ), time() )
			);

			echo '<li class="plh-timeline-item plh-timeline-item--' . esc_attr( $log->action ) . '">';
			echo '<span class="plh-timeline-text">' . esc_html( $text ) . '</span>';
			echo '<span class="plh-muted">' . esc_html( $who . ' · ' . $when ) . '</span>';
			echo '</li>';
		}
		echo '</ul>';

		echo '<p><a href="' . esc_url( Solu_PLH_Admin::page_url( array( 'product_id' => $post->ID ) ) ) . '">' . esc_html__( 'Ver historial completo →', 'solu-product-log-history' ) . '</a></p>';
	}
}
