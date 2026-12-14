<?php
/**
 * Administración: menú, página principal del historial, assets y acciones.
 *
 * Página principal: wp-admin/admin.php?page=solu-product-log-history
 *   ├── Tarjetas de resumen (cambios hoy, productos, precios, usuarios)
 *   ├── Filtros (usuario, acción, campo, origen, fechas, búsqueda ID/SKU/nombre)
 *   └── Tabla (Solu_PLH_List_Table) con filas expandibles "Antes / Ahora"
 *
 * Esta página es de SOLO LECTURA. Borrar registros se hace en
 * "Borrar registros" (class-plh-delete-page.php) con contraseña interna.
 * Exportar CSV: class-plh-export.php.
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Admin {

	/** Hook de la página principal (lo devuelve add_menu_page). */
	private $page_hook = '';

	/** Registra hooks. */
	public function __construct() {
		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		add_filter( 'post_row_actions', array( $this, 'product_row_action' ), 10, 2 );
		add_filter( 'set-screen-option', array( $this, 'save_screen_option' ), 10, 3 );
	}

	/**
	 * URL de la página del historial con argumentos opcionales.
	 *
	 * @param array $args Query args.
	 * @return string
	 */
	public static function page_url( $args = array() ) {
		return add_query_arg( array_merge( array( 'page' => SOLU_PLH_SLUG ), $args ), admin_url( 'admin.php' ) );
	}

	/**
	 * Lee y sanitiza los filtros de $_GET. Lo usan la tabla y la exportación,
	 * así el CSV exporta exactamente lo que se está viendo.
	 *
	 * @return array
	 */
	public static function current_filters() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Solo lectura de filtros.
		$g = wp_unslash( $_GET );
		$f = array(
			'user_id'    => isset( $g['user_id'] ) ? absint( $g['user_id'] ) : 0,
			'action'     => isset( $g['log_action'] ) ? sanitize_key( $g['log_action'] ) : '',
			'source'     => isset( $g['source'] ) ? sanitize_key( $g['source'] ) : '',
			'field'      => isset( $g['field'] ) ? sanitize_key( $g['field'] ) : '',
			'product_id' => isset( $g['product_id'] ) ? absint( $g['product_id'] ) : 0,
			'search'     => isset( $g['s'] ) ? sanitize_text_field( $g['s'] ) : '',
			'date_from'  => isset( $g['date_from'] ) ? sanitize_text_field( $g['date_from'] ) : '',
			'date_to'    => isset( $g['date_to'] ) ? sanitize_text_field( $g['date_to'] ) : '',
		);
		// phpcs:enable

		// Fechas: solo formato Y-m-d.
		foreach ( array( 'date_from', 'date_to' ) as $d ) {
			if ( $f[ $d ] && ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $f[ $d ] ) ) {
				$f[ $d ] = '';
			}
		}
		// La acción debe ser una conocida.
		if ( $f['action'] && ! isset( Solu_PLH_Formatter::actions()[ $f['action'] ] ) ) {
			$f['action'] = '';
		}
		return $f;
	}

	/**
	 * URL de exportación CSV con los filtros actuales.
	 * Usa los MISMOS nombres de parámetro que lee current_filters()
	 * (log_action y s), porque "action" lo usa admin-post.php.
	 *
	 * @param array $f Filtros.
	 * @return string
	 */
	public static function export_url( array $f ) {
		$args = array_filter(
			array(
				'action'     => 'solu_plh_export',
				'user_id'    => $f['user_id'],
				'log_action' => $f['action'],
				'source'     => $f['source'],
				'field'      => $f['field'],
				'product_id' => $f['product_id'],
				's'          => $f['search'],
				'date_from'  => $f['date_from'],
				'date_to'    => $f['date_to'],
			)
		);
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), 'solu_plh_export' );
	}

	/**
	 * Menú. Solo se registra si el usuario tiene acceso (Ajustes → acceso).
	 */
	public function register_menu() {
		if ( ! Solu_PLH_Settings::user_can_view() ) {
			return;
		}

		$this->page_hook = add_menu_page(
			__( 'Historial de productos', 'solu-product-log-history' ),
			__( 'Historial productos', 'solu-product-log-history' ),
			'edit_products',
			SOLU_PLH_SLUG,
			array( $this, 'render_page' ),
			'dashicons-backup',
			26
		);

		// Primer submenú = misma página (para que el menú muestre "Historial").
		add_submenu_page( SOLU_PLH_SLUG, __( 'Historial', 'solu-product-log-history' ), __( 'Historial', 'solu-product-log-history' ), 'edit_products', SOLU_PLH_SLUG, array( $this, 'render_page' ) );

		// Opción de pantalla "Registros por página".
		add_action( 'load-' . $this->page_hook, array( $this, 'screen_options' ) );
	}

	/**
	 * Se ejecuta al cargar la página (antes de imprimir nada):
	 *   - limpia de la URL los parámetros que WP_List_Table agrega al enviar
	 *     el formulario de filtros (_wpnonce, _wp_http_referer) y vuelve a la página 1;
	 *   - agrega la opción "Registros por página" en Opciones de pantalla.
	 */
	public function screen_options() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		if ( isset( $_GET['_wp_http_referer'] ) || isset( $_GET['plh_filter'] ) ) {
			$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
			$drop = array( '_wp_http_referer', '_wpnonce', 'plh_filter' );
			if ( isset( $_GET['plh_filter'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
				$drop[] = 'paged'; // Al aplicar filtros nuevos se vuelve a la página 1.
			}
			$url = remove_query_arg( $drop, $uri );
			// Quitar parámetros vacíos para una URL limpia.
			$parts = wp_parse_url( $url );
			$query = array();
			if ( ! empty( $parts['query'] ) ) {
				wp_parse_str( $parts['query'], $query );
			}
			$query = array_filter( $query, 'strlen' );
			wp_safe_redirect( add_query_arg( $query, admin_url( 'admin.php' ) ) );
			exit;
		}

		add_screen_option(
			'per_page',
			array(
				'label'   => __( 'Registros por página', 'solu-product-log-history' ),
				'default' => (int) Solu_PLH_Settings::get( 'per_page' ),
				'option'  => 'solu_plh_per_page',
			)
		);
	}

	/**
	 * Guarda la opción de pantalla.
	 *
	 * @param mixed  $status Valor actual.
	 * @param string $option Opción.
	 * @param mixed  $value  Valor nuevo.
	 * @return mixed
	 */
	public function save_screen_option( $status, $option, $value ) {
		return 'solu_plh_per_page' === $option ? min( 200, max( 5, absint( $value ) ) ) : $status;
	}

	/**
	 * CSS/JS solo en nuestras páginas y en la edición de productos (metabox).
	 *
	 * @param string $hook Hook de la pantalla.
	 */
	public function enqueue_assets( $hook ) {
		$screen     = get_current_screen();
		$is_ours    = false !== strpos( (string) $hook, SOLU_PLH_SLUG ) || false !== strpos( (string) $hook, 'solu-plh' );
		$is_product = $screen && 'product' === $screen->post_type && 'post' === $screen->base;

		if ( ! $is_ours && ! $is_product ) {
			return;
		}
		wp_enqueue_style( 'solu-plh-admin', SOLU_PLH_URL . 'assets/admin/plh-admin.css', array(), SOLU_PLH_VERSION );
		wp_enqueue_script( 'solu-plh-admin', SOLU_PLH_URL . 'assets/admin/plh-admin.js', array(), SOLU_PLH_VERSION, true );
	}

	/**
	 * Pinta la página principal.
	 */
	public function render_page() {
		if ( ! Solu_PLH_Settings::user_can_view() ) {
			wp_die( esc_html__( 'No tienes permiso para ver el historial.', 'solu-product-log-history' ) );
		}

		$filters = self::current_filters();
		$table   = new Solu_PLH_List_Table( $filters );
		$table->prepare_items();
		$summary = Solu_PLH_Repository::summary();

		// Si se filtra por un producto, se muestra su cabecera con nombre, SKU e ID.
		$product = $filters['product_id'] ? wc_get_product( $filters['product_id'] ) : null;
		?>
		<div class="wrap plh-wrap">
			<h1 class="wp-heading-inline"><?php esc_html_e( 'Historial de cambios de productos', 'solu-product-log-history' ); ?></h1>
			<span class="plh-version">v<?php echo esc_html( SOLU_PLH_VERSION ); ?></span>

			<?php if ( Solu_PLH_Settings::user_can_manage() ) : ?>
				<a href="<?php echo esc_url( self::export_url( $filters ) ); ?>" class="page-title-action"><?php esc_html_e( 'Exportar CSV', 'solu-product-log-history' ); ?></a>
				<a href="<?php echo esc_url( Solu_PLH_Delete_Page::url() ); ?>" class="page-title-action"><?php esc_html_e( 'Borrar registros', 'solu-product-log-history' ); ?></a>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=solu-plh-settings' ) ); ?>" class="page-title-action"><?php esc_html_e( 'Ajustes', 'solu-product-log-history' ); ?></a>
			<?php endif; ?>
			<hr class="wp-header-end">

			<?php if ( $filters['product_id'] ) : ?>
				<div class="plh-product-head">
					<?php if ( $product ) : ?>
						<?php echo $product->get_image( array( 48, 48 ) ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
						<div>
							<strong><?php echo esc_html( $product->get_name() ); ?></strong><br>
							<span class="plh-muted">
								<?php
								/* translators: 1: ID, 2: SKU */
								printf( esc_html__( 'ID %1$s · SKU %2$s', 'solu-product-log-history' ), (int) $product->get_id(), esc_html( $product->get_sku() ? $product->get_sku() : '—' ) );
								?>
							</span>
						</div>
						<a class="button" href="<?php echo esc_url( get_edit_post_link( $product->get_parent_id() ? $product->get_parent_id() : $product->get_id() ) ); ?>"><?php esc_html_e( 'Editar producto', 'solu-product-log-history' ); ?></a>
					<?php else : ?>
						<div><strong><?php /* translators: %d: ID */ printf( esc_html__( 'Producto #%d (ya no existe)', 'solu-product-log-history' ), (int) $filters['product_id'] ); ?></strong></div>
					<?php endif; ?>
					<a class="button-link" href="<?php echo esc_url( self::page_url() ); ?>"><?php esc_html_e( 'Ver todo el historial', 'solu-product-log-history' ); ?></a>
				</div>
			<?php endif; ?>

			<div class="plh-cards">
				<div class="plh-card"><span><?php esc_html_e( 'Cambios hoy', 'solu-product-log-history' ); ?></span><strong><?php echo (int) $summary['today']; ?></strong></div>
				<div class="plh-card"><span><?php esc_html_e( 'Productos modificados (7 días)', 'solu-product-log-history' ); ?></span><strong><?php echo (int) $summary['products']; ?></strong></div>
				<div class="plh-card"><span><?php esc_html_e( 'Cambios de precio (7 días)', 'solu-product-log-history' ); ?></span><strong><?php echo (int) $summary['prices']; ?></strong></div>
				<div class="plh-card"><span><?php esc_html_e( 'Usuarios activos (7 días)', 'solu-product-log-history' ); ?></span><strong><?php echo (int) $summary['users']; ?></strong></div>
			</div>

			<form method="get" class="plh-filters-form">
				<input type="hidden" name="page" value="<?php echo esc_attr( SOLU_PLH_SLUG ); ?>">
				<?php if ( $filters['product_id'] ) : ?>
					<input type="hidden" name="product_id" value="<?php echo (int) $filters['product_id']; ?>">
				<?php endif; ?>
				<?php $table->search_box( __( 'Buscar ID, SKU o nombre', 'solu-product-log-history' ), 'plh-search' ); ?>
				<?php $table->display(); ?>
			</form>

			<p class="plh-footer"><?php esc_html_e( 'Creado por César Auris', 'solu-product-log-history' ); ?></p>
		</div>
		<?php
	}

	/**
	 * Enlace "Historial" en la lista de Productos (al pasar el mouse sobre un producto).
	 *
	 * @param array   $actions Acciones.
	 * @param WP_Post $post    Post.
	 * @return array
	 */
	public function product_row_action( $actions, $post ) {
		if ( 'product' === $post->post_type && Solu_PLH_Settings::user_can_view() ) {
			$actions['solu_plh'] = '<a href="' . esc_url( self::page_url( array( 'product_id' => $post->ID ) ) ) . '">' . esc_html__( 'Historial', 'solu-product-log-history' ) . '</a>';
		}
		return $actions;
	}
}
