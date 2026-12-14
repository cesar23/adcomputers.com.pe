<?php
/**
 * Tabla del historial basada en WP_List_Table (la misma clase que usa
 * WordPress para Entradas, Pedidos, etc.). Ventaja:
 * se ve nativa, trae paginación, ordenación y búsqueda sin CSS externo.
 *
 * Columnas: Fecha | ID | Producto | SKU | Usuario | Acción | Origen | Campos cambiados
 *
 * Cada fila tiene debajo una fila oculta con el detalle "Campo | Antes | Ahora".
 * El botón de la última columna la muestra/oculta (assets/admin/plh-admin.js).
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'WP_List_Table' ) ) {
	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

class Solu_PLH_List_Table extends WP_List_Table {

	/** @var array Filtros activos. */
	private $filters;

	/**
	 * Constructor.
	 *
	 * @param array $filters Filtros (Solu_PLH_Admin::current_filters()).
	 */
	public function __construct( array $filters ) {
		$this->filters = $filters;
		parent::__construct(
			array(
				'singular' => 'plh_log',
				'plural'   => 'plh_logs',
				'ajax'     => false,
			)
		);
	}

	/**
	 * Columnas.
	 *
	 * @return array
	 */
	public function get_columns() {
		return array(
			'created_at'  => __( 'Fecha', 'solu-product-log-history' ),
			'product_id'  => __( 'ID', 'solu-product-log-history' ),
			'product'     => __( 'Producto', 'solu-product-log-history' ),
			'product_sku' => __( 'SKU', 'solu-product-log-history' ),
			'user'        => __( 'Usuario', 'solu-product-log-history' ),
			'action'      => __( 'Acción', 'solu-product-log-history' ),
			'source'      => __( 'Origen', 'solu-product-log-history' ),
			'fields'      => __( 'Campos cambiados', 'solu-product-log-history' ),
		);
	}

	/**
	 * Columnas ordenables: [ columna => [ campo_bd, desc_por_defecto ] ].
	 *
	 * @return array
	 */
	protected function get_sortable_columns() {
		return array(
			'created_at'  => array( 'created_at', true ),
			'product_id'  => array( 'product_id', false ),
			'product'     => array( 'product_name', false ),
			'product_sku' => array( 'product_sku', false ),
			'user'        => array( 'user_login', false ),
			'action'      => array( 'action', false ),
		);
	}

	/**
	 * Columna principal (la que recibe los enlaces de fila en móvil).
	 *
	 * @return string
	 */
	protected function get_default_primary_column_name() {
		return 'product';
	}

	/**
	 * Carga los datos de la página actual.
	 */
	public function prepare_items() {
		$per_page = $this->get_items_per_page( 'solu_plh_per_page', (int) Solu_PLH_Settings::get( 'per_page' ) );
		$page     = $this->get_pagenum();

		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$orderby = isset( $_GET['orderby'] ) ? sanitize_key( wp_unslash( $_GET['orderby'] ) ) : 'id';
		$order   = isset( $_GET['order'] ) ? sanitize_key( wp_unslash( $_GET['order'] ) ) : 'desc';
		// phpcs:enable

		$this->_column_headers = array( $this->get_columns(), array(), $this->get_sortable_columns(), 'product' );
		$this->items           = Solu_PLH_Repository::query( $this->filters, $per_page, $page, $orderby, $order );

		$total = Solu_PLH_Repository::count( $this->filters );
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
				'total_pages' => (int) ceil( $total / $per_page ),
			)
		);
	}

	/** Mensaje cuando no hay registros. */
	public function no_items() {
		esc_html_e( 'No hay cambios registrados con estos filtros.', 'solu-product-log-history' );
	}

	/**
	 * Filtros encima de la tabla.
	 *
	 * @param string $which top|bottom.
	 */
	protected function extra_tablenav( $which ) {
		if ( 'top' !== $which ) {
			return;
		}
		$f = $this->filters;
		?>
		<div class="alignleft actions plh-filters">
			<label class="screen-reader-text" for="plh-user"><?php esc_html_e( 'Usuario', 'solu-product-log-history' ); ?></label>
			<select name="user_id" id="plh-user">
				<option value="0"><?php esc_html_e( 'Todos los usuarios', 'solu-product-log-history' ); ?></option>
				<?php foreach ( Solu_PLH_Repository::distinct_users() as $u ) : ?>
					<?php
					$name = (int) $u->user_id ? ( $u->user_display ? $u->user_display : $u->user_login ) : __( 'Sistema', 'solu-product-log-history' );
					?>
					<option value="<?php echo (int) $u->user_id; ?>" <?php selected( $f['user_id'], (int) $u->user_id ); ?>><?php echo esc_html( $name ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="plh-action"><?php esc_html_e( 'Acción', 'solu-product-log-history' ); ?></label>
			<select name="log_action" id="plh-action">
				<option value=""><?php esc_html_e( 'Todas las acciones', 'solu-product-log-history' ); ?></option>
				<?php foreach ( Solu_PLH_Formatter::actions() as $key => $a ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $f['action'], $key ); ?>><?php echo esc_html( $a[0] ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="plh-field"><?php esc_html_e( 'Campo', 'solu-product-log-history' ); ?></label>
			<select name="field" id="plh-field">
				<option value=""><?php esc_html_e( 'Todos los campos', 'solu-product-log-history' ); ?></option>
				<?php foreach ( Solu_PLH_Formatter::field_labels() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $f['field'], $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label class="screen-reader-text" for="plh-source"><?php esc_html_e( 'Origen', 'solu-product-log-history' ); ?></label>
			<select name="source" id="plh-source">
				<option value=""><?php esc_html_e( 'Todos los orígenes', 'solu-product-log-history' ); ?></option>
				<?php foreach ( Solu_PLH_Formatter::sources() as $key => $label ) : ?>
					<option value="<?php echo esc_attr( $key ); ?>" <?php selected( $f['source'], $key ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>

			<label for="plh-from" class="plh-date-label"><?php esc_html_e( 'Desde', 'solu-product-log-history' ); ?></label>
			<input type="date" name="date_from" id="plh-from" value="<?php echo esc_attr( $f['date_from'] ); ?>">
			<label for="plh-to" class="plh-date-label"><?php esc_html_e( 'Hasta', 'solu-product-log-history' ); ?></label>
			<input type="date" name="date_to" id="plh-to" value="<?php echo esc_attr( $f['date_to'] ); ?>">

			<?php submit_button( __( 'Filtrar', 'solu-product-log-history' ), '', 'plh_filter', false ); ?>
			<?php if ( array_filter( array_diff_key( $f, array( 'product_id' => 0 ) ) ) ) : ?>
				<a class="button-link" href="<?php echo esc_url( Solu_PLH_Admin::page_url( $f['product_id'] ? array( 'product_id' => $f['product_id'] ) : array() ) ); ?>"><?php esc_html_e( 'Quitar filtros', 'solu-product-log-history' ); ?></a>
			<?php endif; ?>
		</div>
		<?php
	}

	/* =====================================================================
	 * Columnas
	 * ===================================================================== */

	/**
	 * Fecha y hora con el formato configurado en Ajustes → Generales.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_created_at( $item ) {
		$date = mysql2date( get_option( 'date_format' ), $item->created_at );
		$time = mysql2date( get_option( 'time_format' ), $item->created_at );
		return esc_html( $date ) . '<br><span class="plh-muted">' . esc_html( $time ) . '</span>';
	}

	/**
	 * ID del producto. Si es variación, también el ID del padre.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_product_id( $item ) {
		$out = '<code>' . (int) $item->product_id . '</code>';
		if ( (int) $item->parent_id ) {
			/* translators: %d: ID del producto padre */
			$out .= '<br><span class="plh-muted">' . esc_html( sprintf( __( 'padre %d', 'solu-product-log-history' ), (int) $item->parent_id ) ) . '</span>';
		}
		return $out;
	}

	/**
	 * Nombre del producto + enlaces (Editar, Ver, Historial del producto).
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_product( $item ) {
		$edit_id = (int) $item->parent_id ? (int) $item->parent_id : (int) $item->product_id;
		$exists  = (bool) get_post( $item->product_id );

		$name = '<strong>' . esc_html( $item->product_name ? $item->product_name : '#' . $item->product_id ) . '</strong>';
		if ( 'variation' === $item->product_type ) {
			$name .= ' <span class="plh-tag">' . esc_html__( 'Variación', 'solu-product-log-history' ) . '</span>';
		}

		$actions = array(
			'history' => '<a href="' . esc_url( Solu_PLH_Admin::page_url( array( 'product_id' => $edit_id ) ) ) . '">' . esc_html__( 'Historial del producto', 'solu-product-log-history' ) . '</a>',
		);
		if ( $exists ) {
			$actions['edit'] = '<a href="' . esc_url( get_edit_post_link( $edit_id ) ) . '">' . esc_html__( 'Editar', 'solu-product-log-history' ) . '</a>';
			if ( $item->product_url ) {
				$actions['view'] = '<a href="' . esc_url( $item->product_url ) . '" target="_blank" rel="noopener">' . esc_html__( 'Ver', 'solu-product-log-history' ) . '</a>';
			}
		}

		return $name . $this->row_actions( $actions );
	}

	/**
	 * SKU.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_product_sku( $item ) {
		return $item->product_sku ? '<code>' . esc_html( $item->product_sku ) . '</code>' : '<span class="plh-muted">—</span>';
	}

	/**
	 * Usuario (o "Sistema" si no había sesión: pedidos, cron).
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_user( $item ) {
		if ( ! (int) $item->user_id ) {
			return '<span class="plh-muted">' . esc_html__( 'Sistema', 'solu-product-log-history' ) . '</span>';
		}
		$name = $item->user_display ? $item->user_display : $item->user_login;
		return esc_html( $name ) . '<br><span class="plh-muted">' . esc_html( $item->user_login ) . '</span>';
	}

	/**
	 * Acción con badge de color.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_action( $item ) {
		return Solu_PLH_Formatter::action_badge( $item->action );
	}

	/**
	 * Origen + referencia (ej. "Pedido #1043 (venta)").
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_source( $item ) {
		$out = esc_html( Solu_PLH_Formatter::source_label( $item->source ) );
		if ( $item->source_ref && 'rest_api' !== $item->source ) {
			$out .= '<br><span class="plh-muted">' . esc_html( $item->source_ref ) . '</span>';
		}
		return $out;
	}

	/**
	 * Chips con los campos cambiados + botón para ver el detalle.
	 *
	 * @param object $item Fila.
	 * @return string
	 */
	protected function column_fields( $item ) {
		$keys  = array_filter( explode( ',', (string) $item->fields_changed ) );
		$chips = '';
		$max   = 4;
		foreach ( array_slice( $keys, 0, $max ) as $k ) {
			$chips .= '<span class="plh-chip">' . esc_html( Solu_PLH_Formatter::field_label( $k ) ) . '</span>';
		}
		if ( count( $keys ) > $max ) {
			$chips .= '<span class="plh-chip">+' . ( count( $keys ) - $max ) . '</span>';
		}
		$button = '<button type="button" class="button button-small plh-toggle" aria-expanded="false" aria-controls="plh-detail-' . (int) $item->id . '">' . esc_html__( 'Ver detalle', 'solu-product-log-history' ) . '</button>';
		return '<div class="plh-chips">' . $chips . '</div>' . $button;
	}

	/**
	 * Fila normal + fila de detalle oculta debajo.
	 *
	 * @param object $item Fila.
	 */
	public function single_row( $item ) {
		parent::single_row( $item );

		$changes = json_decode( (string) $item->changes, true );
		$colspan = count( $this->get_columns() );
		?>
		<tr id="plh-detail-<?php echo (int) $item->id; ?>" class="plh-detail-row" hidden>
			<td colspan="<?php echo (int) $colspan; ?>">
				<div class="plh-detail">
					<p class="plh-detail-meta">
						<?php
						printf(
							/* translators: 1: nombre, 2: ID, 3: SKU */
							esc_html__( '%1$s · ID %2$s · SKU %3$s', 'solu-product-log-history' ),
							'<strong>' . esc_html( $item->product_name ) . '</strong>', // phpcs:ignore WordPress.Security.EscapeOutput
							(int) $item->product_id,
							esc_html( $item->product_sku ? $item->product_sku : '—' )
						);
						echo ' · ' . esc_html( Solu_PLH_Formatter::source_label( $item->source ) );
						if ( $item->source_ref ) {
							echo ' (' . esc_html( $item->source_ref ) . ')';
						}
						if ( $item->ip_address ) {
							echo ' · IP ' . esc_html( $item->ip_address );
						}
						echo ' · ' . esc_html__( 'Registro', 'solu-product-log-history' ) . ' #' . (int) $item->id;
						?>
					</p>
					<?php echo Solu_PLH_Formatter::render_changes( $changes, $item->action ); // phpcs:ignore WordPress.Security.EscapeOutput -- El formatter escapa cada valor. ?>
				</div>
			</td>
		</tr>
		<?php
	}
}
