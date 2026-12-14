<?php
/**
 * Formatter: convierte los valores guardados en algo legible.
 *
 * En la BD se guardan valores "crudos" y normalizados (IDs, 'yes'/'no', '899').
 * Esta clase los traduce al mostrarlos:
 *   - IDs de imagen       → miniatura
 *   - IDs de categoría    → nombres (marcando agregadas / quitadas)
 *   - precios             → con moneda (wc_price)
 *   - textos largos       → diff resaltado con wp_text_diff()
 *   - estados             → etiqueta traducida ("Publicado", "Agotado")
 *
 * Tiene dos salidas:
 *   - HTML  (render_changes / format_html) → pantalla de admin
 *   - Texto (format_plain)                 → exportación CSV
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Formatter {

	/** Campos que se muestran como diff de texto. */
	const TEXT_DIFF_FIELDS = array( 'name', 'description', 'short_description', 'purchase_note' );

	/** Campos con precio. */
	const PRICE_FIELDS = array( 'regular_price', 'sale_price' );

	/** Campos que son listas de IDs de término. */
	const TERM_FIELDS = array( 'category_ids', 'tag_ids' );

	/** Campos que son listas de IDs de producto. */
	const PRODUCT_LIST_FIELDS = array( 'upsell_ids', 'cross_sell_ids' );

	/** Campos booleanos ('yes'/'no'). */
	const BOOL_FIELDS = array( 'featured', 'manage_stock', 'sold_individually', 'reviews_allowed', 'virtual', 'downloadable' );

	/**
	 * Todos los campos que el plugin sabe registrar, con su etiqueta.
	 * Las claves son las mismas que usa la API de WooCommerce (WC_Product::get_*).
	 * Para registrar un campo nuevo basta con agregarlo aquí (o con el filtro).
	 *
	 * @return array
	 */
	public static function field_labels() {
		$labels = array(
			// Identificación.
			'name'               => __( 'Nombre', 'solu-product-log-history' ),
			'sku'                => __( 'SKU', 'solu-product-log-history' ),
			'global_unique_id'   => __( 'GTIN / EAN / UPC', 'solu-product-log-history' ),
			'slug'               => __( 'Slug (URL)', 'solu-product-log-history' ),
			'status'             => __( 'Estado', 'solu-product-log-history' ),
			'catalog_visibility' => __( 'Visibilidad en catálogo', 'solu-product-log-history' ),
			'featured'           => __( 'Destacado', 'solu-product-log-history' ),
			// Contenido.
			'description'        => __( 'Descripción', 'solu-product-log-history' ),
			'short_description'  => __( 'Descripción corta', 'solu-product-log-history' ),
			'purchase_note'      => __( 'Nota de compra', 'solu-product-log-history' ),
			// Precio.
			'regular_price'      => __( 'Precio normal', 'solu-product-log-history' ),
			'sale_price'         => __( 'Precio rebajado', 'solu-product-log-history' ),
			'date_on_sale_from'  => __( 'Oferta desde', 'solu-product-log-history' ),
			'date_on_sale_to'    => __( 'Oferta hasta', 'solu-product-log-history' ),
			'tax_status'         => __( 'Estado de impuesto', 'solu-product-log-history' ),
			'tax_class'          => __( 'Clase de impuesto', 'solu-product-log-history' ),
			// Inventario.
			'manage_stock'       => __( 'Gestionar stock', 'solu-product-log-history' ),
			'stock_quantity'     => __( 'Stock', 'solu-product-log-history' ),
			'stock_status'       => __( 'Estado de stock', 'solu-product-log-history' ),
			'backorders'         => __( 'Reservas', 'solu-product-log-history' ),
			'low_stock_amount'   => __( 'Umbral de stock bajo', 'solu-product-log-history' ),
			'sold_individually'  => __( 'Vendido individualmente', 'solu-product-log-history' ),
			// Envío.
			'weight'             => __( 'Peso', 'solu-product-log-history' ),
			'length'             => __( 'Largo', 'solu-product-log-history' ),
			'width'              => __( 'Ancho', 'solu-product-log-history' ),
			'height'             => __( 'Alto', 'solu-product-log-history' ),
			'shipping_class_id'  => __( 'Clase de envío', 'solu-product-log-history' ),
			// Organización.
			'category_ids'       => __( 'Categorías', 'solu-product-log-history' ),
			'tag_ids'            => __( 'Etiquetas', 'solu-product-log-history' ),
			'attributes'         => __( 'Atributos', 'solu-product-log-history' ),
			'default_attributes' => __( 'Atributos por defecto', 'solu-product-log-history' ),
			'upsell_ids'         => __( 'Ventas dirigidas', 'solu-product-log-history' ),
			'cross_sell_ids'     => __( 'Ventas cruzadas', 'solu-product-log-history' ),
			// Imágenes.
			'image_id'           => __( 'Imagen destacada', 'solu-product-log-history' ),
			'gallery_image_ids'  => __( 'Galería', 'solu-product-log-history' ),
			// Otros.
			'virtual'            => __( 'Virtual', 'solu-product-log-history' ),
			'downloadable'       => __( 'Descargable', 'solu-product-log-history' ),
			'reviews_allowed'    => __( 'Permitir valoraciones', 'solu-product-log-history' ),
			'menu_order'         => __( 'Orden de menú', 'solu-product-log-history' ),
		);
		return apply_filters( 'solu_plh_field_labels', $labels );
	}

	/**
	 * Etiqueta de un campo.
	 *
	 * @param string $key Clave.
	 * @return string
	 */
	public static function field_label( $key ) {
		$labels = self::field_labels();
		return isset( $labels[ $key ] ) ? $labels[ $key ] : ucfirst( str_replace( '_', ' ', $key ) );
	}

	/**
	 * Etiquetas de acción + clase CSS del badge.
	 *
	 * @return array [ acción => [ etiqueta, clase ] ]
	 */
	public static function actions() {
		return array(
			'created'  => array( __( 'Creado', 'solu-product-log-history' ), 'plh-badge--created' ),
			'updated'  => array( __( 'Actualizado', 'solu-product-log-history' ), 'plh-badge--updated' ),
			'trashed'  => array( __( 'A papelera', 'solu-product-log-history' ), 'plh-badge--trashed' ),
			'restored' => array( __( 'Restaurado', 'solu-product-log-history' ), 'plh-badge--restored' ),
			'deleted'  => array( __( 'Eliminado', 'solu-product-log-history' ), 'plh-badge--deleted' ),
		);
	}

	/**
	 * Etiquetas de origen del cambio.
	 *
	 * @return array
	 */
	public static function sources() {
		return array(
			'editor'     => __( 'Editor de producto', 'solu-product-log-history' ),
			'quick_edit' => __( 'Edición rápida', 'solu-product-log-history' ),
			'bulk_edit'  => __( 'Edición masiva', 'solu-product-log-history' ),
			'rest_api'   => __( 'API REST', 'solu-product-log-history' ),
			'api_sync'   => __( 'API Sync (api_rest_sync)', 'solu-product-log-history' ), // Lo escribe la API externa, no el plugin.
			'import'     => __( 'Importador', 'solu-product-log-history' ),
			'order'      => __( 'Pedido', 'solu-product-log-history' ),
			'cron'       => __( 'Tarea programada', 'solu-product-log-history' ),
			'cli'        => __( 'WP-CLI', 'solu-product-log-history' ),
			'frontend'   => __( 'Frontend', 'solu-product-log-history' ),
		);
	}

	/**
	 * Badge HTML de una acción.
	 *
	 * @param string $action Acción.
	 * @return string
	 */
	public static function action_badge( $action ) {
		$all = self::actions();
		list( $label, $class ) = isset( $all[ $action ] ) ? $all[ $action ] : array( $action, '' );
		return '<span class="plh-badge ' . esc_attr( $class ) . '">' . esc_html( $label ) . '</span>';
	}

	/**
	 * Etiqueta de origen.
	 *
	 * @param string $source Origen.
	 * @return string
	 */
	public static function source_label( $source ) {
		$all = self::sources();
		return isset( $all[ $source ] ) ? $all[ $source ] : (string) $source;
	}

	/* =====================================================================
	 * SALIDA HTML
	 * ===================================================================== */

	/**
	 * Tabla "Campo | Antes | Ahora" del detalle de un registro.
	 *
	 * @param array  $changes Cambios decodificados.
	 * @param string $action  Acción del registro.
	 * @return string HTML.
	 */
	public static function render_changes( $changes, $action ) {
		if ( empty( $changes ) || ! is_array( $changes ) ) {
			return '<p class="plh-muted">' . esc_html__( 'Sin detalle de campos.', 'solu-product-log-history' ) . '</p>';
		}

		$caption = '';
		if ( 'created' === $action ) {
			$caption = __( 'Valores iniciales', 'solu-product-log-history' );
		} elseif ( 'deleted' === $action ) {
			$caption = __( 'Últimos valores antes de eliminar', 'solu-product-log-history' );
		}

		$html  = $caption ? '<p class="plh-muted"><strong>' . esc_html( $caption ) . '</strong></p>' : '';
		$html .= '<table class="plh-changes widefat striped"><thead><tr>';
		$html .= '<th class="plh-col-field">' . esc_html__( 'Campo', 'solu-product-log-history' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Antes', 'solu-product-log-history' ) . '</th>';
		$html .= '<th>' . esc_html__( 'Ahora', 'solu-product-log-history' ) . '</th>';
		$html .= '</tr></thead><tbody>';

		foreach ( $changes as $key => $pair ) {
			$before = isset( $pair['before'] ) ? $pair['before'] : '';
			$after  = isset( $pair['after'] ) ? $pair['after'] : '';
			$label  = esc_html( self::field_label( $key ) );

			// Textos: un diff en una celda que ocupa "Antes" y "Ahora".
			// Si un lado está vacío, el diff no aporta: se muestra "vacío" y el texto.
			if ( 'updated' === $action && in_array( $key, self::TEXT_DIFF_FIELDS, true ) && is_string( $before ) && is_string( $after ) && '' !== trim( $before ) && '' !== trim( $after ) ) {
				$diff = self::text_diff( $before, $after );
				if ( $diff ) {
					$html .= '<tr><th class="plh-col-field">' . $label . '</th><td colspan="2" class="plh-diff">' . $diff . '</td></tr>';
					continue;
				}
			}

			$html .= '<tr><th class="plh-col-field">' . $label . '</th>';
			$html .= '<td>' . self::format_html( $key, $before, $after, 'before' ) . '</td>';
			$html .= '<td>' . self::format_html( $key, $after, $before, 'after' ) . '</td></tr>';
		}

		$html .= '</tbody></table>';
		return $html;
	}

	/**
	 * Formatea UN valor en HTML.
	 *
	 * @param string $key   Campo.
	 * @param mixed  $value Valor a mostrar.
	 * @param mixed  $other El valor del otro lado (para marcar agregados/quitados).
	 * @param string $side  'before' | 'after'.
	 * @return string HTML seguro.
	 */
	public static function format_html( $key, $value, $other, $side ) {
		$empty = '<span class="plh-muted">' . esc_html__( 'vacío', 'solu-product-log-history' ) . '</span>';

		// Imagen destacada.
		if ( 'image_id' === $key ) {
			return $value ? self::thumb( (int) $value ) : $empty;
		}

		// Galería: miniaturas; se marcan las quitadas (antes) y agregadas (ahora).
		if ( 'gallery_image_ids' === $key ) {
			$ids   = self::to_ids( $value );
			$other = self::to_ids( $other );
			if ( ! $ids ) {
				return $empty;
			}
			$out = '';
			foreach ( $ids as $id ) {
				$class = '';
				if ( ! in_array( $id, $other, true ) ) {
					$class = 'before' === $side ? 'plh-removed' : 'plh-added';
				}
				$out .= self::thumb( $id, $class );
			}
			$removed = count( array_diff( $other, $ids ) );
			if ( 'after' === $side && $removed ) {
				/* translators: %d: número de imágenes */
				$out .= ' <span class="plh-muted">' . esc_html( sprintf( _n( '%d imagen quitada', '%d imágenes quitadas', $removed, 'solu-product-log-history' ), $removed ) ) . '</span>';
			}
			// Mismas imágenes en distinto orden.
			if ( 'after' === $side && ! $removed && ! array_diff( $ids, $other ) && $ids !== $other ) {
				$out .= ' <span class="plh-muted">' . esc_html__( 'orden cambiado', 'solu-product-log-history' ) . '</span>';
			}
			return $out;
		}

		// Clase de envío: un solo término de la taxonomía product_shipping_class.
		if ( 'shipping_class_id' === $key ) {
			return esc_html( self::format_plain( $key, $value ) );
		}

		// Categorías / etiquetas / productos relacionados: lista con marcas.
		if ( in_array( $key, self::TERM_FIELDS, true ) || in_array( $key, self::PRODUCT_LIST_FIELDS, true ) ) {
			$ids   = self::to_ids( $value );
			$other = self::to_ids( $other );
			if ( ! $ids ) {
				return $empty;
			}
			$items = array();
			foreach ( $ids as $id ) {
				$name  = in_array( $key, self::PRODUCT_LIST_FIELDS, true ) ? self::product_name( $id ) : self::term_name( $id );
				$class = '';
				if ( ! in_array( $id, $other, true ) ) {
					$class = 'before' === $side ? 'plh-removed' : 'plh-added';
				}
				$items[] = $class ? '<span class="' . esc_attr( $class ) . '">' . esc_html( $name ) . '</span>' : esc_html( $name );
			}
			return implode( ', ', $items );
		}

		if ( '' === $value || null === $value || array() === $value ) {
			return $empty;
		}

		if ( in_array( $key, self::PRICE_FIELDS, true ) && is_numeric( $value ) ) {
			$class = 'before' === $side ? 'plh-removed' : 'plh-added';
			return '<span class="' . $class . '">' . wp_kses_post( wc_price( $value ) ) . '</span>';
		}

		if ( 'description' === $key || 'short_description' === $key ) {
			// Contenido HTML: se muestra como texto plano recortado.
			return esc_html( wp_trim_words( wp_strip_all_tags( (string) $value ), 60 ) );
		}

		return esc_html( self::format_plain( $key, $value ) );
	}

	/**
	 * Diff de texto con el renderizador propio de WordPress.
	 * Se compara el texto SIN etiquetas HTML para que el diff sea legible.
	 *
	 * @param string $before Antes.
	 * @param string $after  Después.
	 * @return string HTML del diff o '' si no hay diferencia visible.
	 */
	private static function text_diff( $before, $after ) {
		if ( ! function_exists( 'wp_text_diff' ) ) {
			require_once ABSPATH . WPINC . '/pluggable.php';
		}
		$b = self::text_for_diff( $before );
		$a = self::text_for_diff( $after );
		if ( $a === $b ) {
			return '';
		}
		return (string) wp_text_diff(
			$b,
			$a,
			array(
				'title_left'      => __( 'Antes', 'solu-product-log-history' ),
				'title_right'     => __( 'Ahora', 'solu-product-log-history' ),
				'show_split_view' => true,
			)
		);
	}

	/**
	 * Prepara texto para diff: sin HTML, un párrafo por línea.
	 *
	 * @param string $text Texto.
	 * @return string
	 */
	private static function text_for_diff( $text ) {
		$text = preg_replace( '#<(br|/p|/li|/h[1-6]|/div)[^>]*>#i', "\n", (string) $text );
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( "/\n{2,}/", "\n", $text );
		return trim( html_entity_decode( $text, ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * Miniatura de un adjunto (o aviso si fue eliminado).
	 *
	 * @param int    $id    ID de adjunto.
	 * @param string $class Clase extra.
	 * @return string
	 */
	private static function thumb( $id, $class = '' ) {
		$img = wp_get_attachment_image( $id, array( 48, 48 ), false, array( 'class' => 'plh-thumb' ) );
		if ( ! $img ) {
			/* translators: %d: ID de imagen */
			$img = '<span class="plh-thumb plh-thumb--missing" title="' . esc_attr( sprintf( __( 'Imagen #%d (eliminada)', 'solu-product-log-history' ), $id ) ) . '">#' . (int) $id . '</span>';
		}
		$url = wp_get_attachment_url( $id );
		if ( $url ) {
			$img = '<a href="' . esc_url( $url ) . '" target="_blank" rel="noopener">' . $img . '</a>';
		}
		return '<span class="plh-thumb-wrap ' . esc_attr( $class ) . '">' . $img . '</span>';
	}

	/* =====================================================================
	 * SALIDA TEXTO (CSV)
	 * ===================================================================== */

	/**
	 * Formatea un valor como texto plano (para CSV y para los casos simples del HTML).
	 *
	 * @param string $key   Campo.
	 * @param mixed  $value Valor.
	 * @return string
	 */
	public static function format_plain( $key, $value ) {
		if ( '' === $value || null === $value || array() === $value ) {
			return '';
		}

		if ( in_array( $key, self::BOOL_FIELDS, true ) ) {
			return wc_string_to_bool( $value ) ? __( 'Sí', 'solu-product-log-history' ) : __( 'No', 'solu-product-log-history' );
		}

		switch ( $key ) {
			case 'regular_price':
			case 'sale_price':
				return is_numeric( $value ) ? html_entity_decode( wp_strip_all_tags( wc_price( $value ) ), ENT_QUOTES, 'UTF-8' ) : (string) $value;

			case 'stock_status':
				$opts = wc_get_product_stock_status_options();
				return isset( $opts[ $value ] ) ? $opts[ $value ] : (string) $value;

			case 'backorders':
				$opts = wc_get_product_backorder_options();
				return isset( $opts[ $value ] ) ? $opts[ $value ] : (string) $value;

			case 'catalog_visibility':
				$opts = wc_get_product_visibility_options();
				return isset( $opts[ $value ] ) ? $opts[ $value ] : (string) $value;

			case 'status':
				$obj = get_post_status_object( $value );
				return $obj ? $obj->label : (string) $value;

			case 'tax_status':
				$opts = array(
					'taxable'  => __( 'Imponible', 'solu-product-log-history' ),
					'shipping' => __( 'Solo envío', 'solu-product-log-history' ),
					'none'     => __( 'Ninguno', 'solu-product-log-history' ),
				);
				return isset( $opts[ $value ] ) ? $opts[ $value ] : (string) $value;

			case 'stock_quantity':
				/* translators: %s: cantidad */
				return sprintf( __( '%s unid.', 'solu-product-log-history' ), $value );

			case 'weight':
				return $value . ' ' . get_option( 'woocommerce_weight_unit' );

			case 'length':
			case 'width':
			case 'height':
				return $value . ' ' . get_option( 'woocommerce_dimension_unit' );

			case 'image_id':
				return '#' . (int) $value . ' ' . (string) wp_get_attachment_url( (int) $value );

			case 'gallery_image_ids':
				return implode( ', ', array_map( function ( $id ) {
					return '#' . $id;
				}, self::to_ids( $value ) ) );

			case 'shipping_class_id':
				$term = (int) $value ? get_term( (int) $value, 'product_shipping_class' ) : null;
				if ( $term && ! is_wp_error( $term ) ) {
					return $term->name;
				}
				return __( 'Sin clase de envío', 'solu-product-log-history' );

			case 'category_ids':
			case 'tag_ids':
				return implode( ', ', array_map( array( __CLASS__, 'term_name' ), self::to_ids( $value ) ) );

			case 'upsell_ids':
			case 'cross_sell_ids':
				return implode( ', ', array_map( array( __CLASS__, 'product_name' ), self::to_ids( $value ) ) );

			case 'description':
			case 'short_description':
				return self::text_for_diff( (string) $value );
		}

		if ( is_array( $value ) ) {
			// Atributos u otros arrays: "Clave: valor; Clave: valor".
			$parts = array();
			foreach ( $value as $k => $v ) {
				$v       = is_array( $v ) ? implode( ', ', $v ) : (string) $v;
				$parts[] = is_int( $k ) ? $v : $k . ': ' . $v;
			}
			return implode( '; ', $parts );
		}

		return (string) $value;
	}

	/* =====================================================================
	 * AYUDANTES
	 * ===================================================================== */

	/**
	 * Cualquier valor → array de enteros.
	 *
	 * @param mixed $value Valor.
	 * @return int[]
	 */
	private static function to_ids( $value ) {
		if ( is_string( $value ) ) {
			$value = '' === $value ? array() : explode( ',', $value );
		}
		return array_values( array_filter( array_map( 'intval', (array) $value ) ) );
	}

	/**
	 * Nombre de un término (o "#ID (eliminado)").
	 *
	 * @param int $id ID.
	 * @return string
	 */
	public static function term_name( $id ) {
		$term = get_term( (int) $id );
		/* translators: %d: ID */
		return ( $term && ! is_wp_error( $term ) ) ? $term->name : sprintf( __( '#%d (eliminado)', 'solu-product-log-history' ), $id );
	}

	/**
	 * Nombre de un producto (o "#ID").
	 *
	 * @param int $id ID.
	 * @return string
	 */
	public static function product_name( $id ) {
		$title = get_the_title( (int) $id );
		return $title ? $title : '#' . (int) $id;
	}
}
