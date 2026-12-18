<?php
/**
 * Clase para funcionalidades de WooCommerce en el admin
 *
 * Añade filtros de "Destacados", "Stock" e "Imagen" al listado de productos en el admin.
 *
 * @package Solu_Admin_Utils
 * @since 1.2.0
 * @author César Auris
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Clase principal para funcionalidades de WooCommerce
 */
class Solu_Admin_WooCommerce {

  /**
   * Constructor: registra los hooks.
   */
  public function __construct() {
    // Dropdowns (filtros) arriba del listado de productos
    add_action('restrict_manage_posts', [$this, 'render_filters']);

    // Aplicar filtros a la consulta principal del listado
    add_action('pre_get_posts', [$this, 'apply_filters_to_query']);

    // Agregar estilos CSS personalizados
    add_action('admin_head', [$this, 'add_custom_styles']);
  }

  // >>> AQUÍ VA TU MÉTODO add_custom_styles() SIN CAMBIOS <<<

  /**
   * Lee un parámetro GET de forma segura.
   *
   * @param string $key Nombre del parámetro.
   * @return string Valor saneado o cadena vacía.
   */
  private function get_param(string $key): string {
    return isset($_GET[$key]) ? sanitize_text_field(wp_unslash($_GET[$key])) : '';
  }

  /**
   * Renderiza los filtros de "Destacados", "Stock" e "Imagen" en el listado
   *
   * @param string $post_type Tipo de post actual
   */
  public function render_filters($post_type) {
    if ($post_type !== 'product') {
      return;
    }

    $featured_selected = $this->get_param('featured_filter');
    $stock_selected    = $this->get_param('stock_filter');
    $imagen_selected   = $this->get_param('imagen_filter');
    ?>
    <div class="solu-filters-container">
      <!-- Filtro Destacados: cualquiera / sí / no -->
      <label for="featured_filter" class="screen-reader-text"><?php esc_html_e('Filtrar por destacados', 'solu-admin-utils'); ?></label>
      <select name="featured_filter" id="featured_filter" class="solu-admin-filter">
        <option value=""><?php esc_html_e('Destacados (todos)', 'solu-admin-utils'); ?></option>
        <option value="yes" <?php selected($featured_selected, 'yes'); ?>><?php esc_html_e('Destacados: Sí', 'solu-admin-utils'); ?></option>
        <option value="no"  <?php selected($featured_selected, 'no');  ?>><?php esc_html_e('Destacados: No', 'solu-admin-utils'); ?></option>
      </select>

      <!-- Filtro Stock: cualquiera / en stock / sin stock -->
      <label for="stock_filter" class="screen-reader-text"><?php esc_html_e('Filtrar por stock', 'solu-admin-utils'); ?></label>
      <select name="stock_filter" id="stock_filter" class="solu-admin-filter">
        <option value=""><?php esc_html_e('Stock (todos)', 'solu-admin-utils'); ?></option>
        <option value="instock"    <?php selected($stock_selected, 'instock');    ?>><?php esc_html_e('En stock', 'solu-admin-utils'); ?></option>
        <option value="outofstock" <?php selected($stock_selected, 'outofstock'); ?>><?php esc_html_e('Sin stock', 'solu-admin-utils'); ?></option>
      </select>

      <!-- Filtro Imagen: cualquiera / con imagen / sin imagen -->
      <label for="imagen_filter" class="screen-reader-text"><?php esc_html_e('Filtrar por imagen', 'solu-admin-utils'); ?></label>
      <select name="imagen_filter" id="imagen_filter" class="solu-admin-filter">
        <option value=""><?php esc_html_e('Imagen (todos)', 'solu-admin-utils'); ?></option>
        <option value="yes" <?php selected($imagen_selected, 'yes'); ?>><?php esc_html_e('Con imagen', 'solu-admin-utils'); ?></option>
        <option value="no"  <?php selected($imagen_selected, 'no');  ?>><?php esc_html_e('Sin imagen', 'solu-admin-utils'); ?></option>
      </select>
    </div>
    <?php
  }

  /**
   * Aplica los filtros seleccionados a la WP_Query del listado
   *
   * @param WP_Query $query Objeto de consulta
   */
  public function apply_filters_to_query($query) {
    if (!is_admin() || !$query->is_main_query()) {
      return;
    }
    if ($query->get('post_type') !== 'product') {
      return;
    }

    $featured_filter = $this->get_param('featured_filter');
    $stock_filter    = $this->get_param('stock_filter');
    $imagen_filter   = $this->get_param('imagen_filter');

    // Filtro Destacados (tax_query)
    if (in_array($featured_filter, ['yes', 'no'], true)) {
      $tax_query   = (array) $query->get('tax_query');
      $tax_query[] = [
        'taxonomy' => 'product_visibility',
        'field'    => 'name',
        'terms'    => ['featured'],
        'operator' => ($featured_filter === 'yes') ? 'IN' : 'NOT IN',
      ];
      $query->set('tax_query', $tax_query);
    }

    // Filtro Stock (meta_query)
    if (in_array($stock_filter, ['instock', 'outofstock'], true)) {
      $meta_query   = (array) $query->get('meta_query');
      $meta_query[] = [
        'key'   => '_stock_status',
        'value' => $stock_filter,
      ];
      $query->set('meta_query', $meta_query);
    }

    // Filtro Imagen destacada
    if (in_array($imagen_filter, ['yes', 'no'], true)) {
      $meta_query   = (array) $query->get('meta_query');
      $meta_query[] = $this->image_meta_clause($imagen_filter === 'yes');
      $query->set('meta_query', $meta_query);
    }
  }

  /**
   * Cláusula meta_query para filtrar por imagen destacada ('_thumbnail_id').
   *
   * @param bool $with_image true = con imagen; false = sin imagen.
   * @return array
   */
  private function image_meta_clause(bool $with_image): array {
    if ($with_image) {
      // Con imagen: el meta existe y tiene valor
      return [
        'key'     => '_thumbnail_id',
        'value'   => '',
        'compare' => '!=',
      ];
    }

    // Sin imagen: el meta no existe o está vacío
    return [
      'relation' => 'OR',
      [
        'key'     => '_thumbnail_id',
        'compare' => 'NOT EXISTS',
      ],
      [
        'key'     => '_thumbnail_id',
        'value'   => '',
        'compare' => '=',
      ],
    ];
  }
}

/**
 * Inicializa la funcionalidad de WooCommerce de forma segura
 *
 * @return void
 * @since 1.2.0
 */
function solu_admin_woocommerce_init(): void {
    // Solo en el admin y en el listado de productos
    if (!is_admin() || !isset($_GET['post_type']) || $_GET['post_type'] !== 'product') {
        return;
    }

    // Verificar si WooCommerce está activo
    if (!in_array('woocommerce/woocommerce.php', apply_filters('active_plugins', get_option('active_plugins')))) {
        AdminNotices::show_missing_dependency('Solu Admin Utils', 'WooCommerce');
        solu_log('Plugin no activado: WooCommerce no está disponible', 'error');
        return;
    }

    // Guardar la instancia (el constructor registra los hooks)
    $GLOBALS['solu_admin_woocommerce'] = new Solu_Admin_WooCommerce();
    AdminNotices::show_success('Filtros de Solu Admin Utils disponibles para productos');
}

// Inicializar cuando WordPress esté listo
add_action('admin_init', 'solu_admin_woocommerce_init');
