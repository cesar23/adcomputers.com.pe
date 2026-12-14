<?php
/**
 * Tracker: captura los cambios de productos y los guarda en el historial.
 *
 * ===========================================================================
 * CÓMO FUNCIONA (resumen)
 * ===========================================================================
 *
 * 1. Varios hooks "escuchan" cambios en productos y variaciones:
 *
 *    a) woocommerce_before_product_object_save (y ..._variation_...)
 *       → Fuente principal. Antes de guardar, el objeto WC_Product tiene:
 *           $product->get_data()     = valores ORIGINALES (de la BD)
 *           $product->get_changes()  = valores NUEVOS que se van a guardar
 *         Así se capturan precio, stock, SKU, categorías, galería, etc.
 *         desde CUALQUIER origen: editor, edición rápida/masiva, API REST,
 *         importador, otros plugins que usen la API de WooCommerce.
 *
 *    b) post_updated
 *       → Título, contenido, extracto, estado y slug. Necesario porque en el
 *         editor clásico WordPress guarda el post ANTES de que WooCommerce
 *         cargue el producto, así que (a) ya no ve esos cambios.
 *
 *    c) update_post_meta / added_post_meta / delete_post_meta
 *       → Red de seguridad para metadatos clave (_thumbnail_id, galería,
 *         precios, SKU, stock) cuando otro código los cambia directamente
 *         con update_post_meta() sin pasar por la API de WooCommerce.
 *
 *    d) woocommerce_product_before_set_stock / woocommerce_product_set_stock
 *       → Stock que cambia por pedidos (WooCommerce usa SQL directo ahí,
 *         así que ni (a) ni (c) lo verían).
 *
 *    e) transition_post_status, wp_trash_post, untrashed_post, before_delete_post
 *       → Acciones: creado, enviado a papelera, restaurado, eliminado.
 *
 * 2. Todos los hooks escriben en un BUFFER en memoria (self::$buffer), con
 *    una entrada por producto. Si el mismo campo se detecta dos veces
 *    (ej. por (a) y por (c)), se conserva el "antes" más antiguo y el
 *    "después" más reciente. Así no hay registros duplicados.
 *
 * 3. Al final de la petición ('shutdown') se escribe UNA fila por producto.
 *    Si un campo terminó igual que al inicio, se descarta.
 *
 * El buffer es por ID de producto: en una edición masiva cada producto
 * guarda solo SUS cambios.
 * ===========================================================================
 *
 * @package SoluProductLogHistory
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Solu_PLH_Tracker {

	/** Tipos de post que se registran. */
	const POST_TYPES = array( 'product', 'product_variation' );

	/**
	 * Meta temporal: "este producto se creó por autoguardado y aún falta
	 * registrar su creación". Ver on_transition_status() y flush().
	 */
	const PENDING_CREATE_META = '_solu_plh_pending_create';

	/**
	 * Buffer de cambios pendientes, indexado por ID de producto.
	 *
	 * [ product_id => [
	 *     'action'  => 'updated'|'created'|'trashed'|'restored'|'deleted',
	 *     'changes' => [ campo => [ 'before' => x, 'after' => y ] ],
	 *     'info'    => [ datos del producto: nombre, sku, padre, url, tipo ],
	 *     'source'  => 'editor'|..., 'source_ref' => '...'
	 * ] ]
	 *
	 * @var array
	 */
	private static $buffer = array();

	/** Prioridad de acciones: si hay varias en la misma petición, gana la mayor. */
	private static $action_priority = array(
		'updated'  => 1,
		'created'  => 2,
		'restored' => 3,
		'trashed'  => 4,
		'deleted'  => 5,
	);

	/** Contexto de pedido (si el stock cambia por un pedido). */
	private static $order_ctx = null;

	/** Caché de tipo de post por ID. */
	private static $type_cache = array();

	/**
	 * Mapeo post (wp_posts) → clave de campo del historial.
	 * Se usan las MISMAS claves que la API de WooCommerce para poder fusionar.
	 */
	private static $post_field_map = array(
		'post_title'   => 'name',
		'post_content' => 'description',
		'post_excerpt' => 'short_description',
		'post_status'  => 'status',
		'post_name'    => 'slug',
		'menu_order'   => 'menu_order',
	);

	/** Mapeo meta (wp_postmeta) → clave de campo del historial. */
	private static $meta_map = array(
		'_thumbnail_id'          => 'image_id',
		'_product_image_gallery' => 'gallery_image_ids',
		'_regular_price'         => 'regular_price',
		'_sale_price'            => 'sale_price',
		'_sku'                   => 'sku',
		'_stock'                 => 'stock_quantity',
		'_stock_status'          => 'stock_status',
	);

	/**
	 * Registra todos los hooks. Se llama una vez desde Solu_PLH_Plugin.
	 */
	public static function init() {
		// (a) API CRUD de WooCommerce.
		add_action( 'woocommerce_before_product_object_save', array( __CLASS__, 'on_wc_before_save' ), 10, 1 );
		add_action( 'woocommerce_before_product_variation_object_save', array( __CLASS__, 'on_wc_before_save' ), 10, 1 );

		// (b) Campos del post.
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );

		// (c) Metadatos clave.
		add_action( 'update_post_meta', array( __CLASS__, 'on_update_meta' ), 10, 4 );
		add_action( 'added_post_meta', array( __CLASS__, 'on_added_meta' ), 10, 4 );
		add_action( 'delete_post_meta', array( __CLASS__, 'on_delete_meta' ), 10, 4 );

		// (d) Stock por pedidos.
		add_action( 'woocommerce_product_before_set_stock', array( __CLASS__, 'on_before_set_stock' ), 10, 1 );
		add_action( 'woocommerce_variation_before_set_stock', array( __CLASS__, 'on_before_set_stock' ), 10, 1 );
		add_action( 'woocommerce_product_set_stock', array( __CLASS__, 'on_after_set_stock' ), 10, 1 );
		add_action( 'woocommerce_variation_set_stock', array( __CLASS__, 'on_after_set_stock' ), 10, 1 );
		add_filter( 'woocommerce_can_reduce_order_stock', array( __CLASS__, 'on_order_reduce' ), 9999, 2 );
		add_filter( 'woocommerce_can_restore_order_stock', array( __CLASS__, 'on_order_restore' ), 9999, 2 );
		add_action( 'woocommerce_reduce_order_stock', array( __CLASS__, 'clear_order_ctx' ) );
		add_action( 'woocommerce_restore_order_stock', array( __CLASS__, 'clear_order_ctx' ) );

		// (e) Ciclo de vida.
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_status' ), 10, 3 );
		add_action( 'wp_trash_post', array( __CLASS__, 'on_trash' ), 10, 1 );
		add_action( 'untrashed_post', array( __CLASS__, 'on_untrash' ), 10, 1 );
		add_action( 'before_delete_post', array( __CLASS__, 'on_before_delete' ), 10, 1 );

		// Escritura final. Prioridad baja para correr después de todo lo demás.
		add_action( 'shutdown', array( __CLASS__, 'flush' ), 1 );
	}

	/* =====================================================================
	 * (a) WooCommerce CRUD
	 * ===================================================================== */

	/**
	 * Antes de guardar un producto: compara get_data() (original) con get_changes() (nuevo).
	 *
	 * @param WC_Product $product Producto que se va a guardar.
	 */
	public static function on_wc_before_save( $product ) {
		$id = $product->get_id();
		if ( ! $id ) {
			return; // Producto nuevo sin ID todavía: lo registra on_transition_status().
		}

		$original = $product->get_data();
		$tracked  = self::tracked_fields();

		foreach ( $product->get_changes() as $key => $new_value ) {
			if ( ! isset( $tracked[ $key ] ) ) {
				continue; // Campo no registrado (date_modified, total_sales, etc.).
			}
			$old_value = array_key_exists( $key, $original ) ? $original[ $key ] : null;
			self::record( $id, $key, $old_value, $new_value );
		}
	}

	/* =====================================================================
	 * (b) Campos del post
	 * ===================================================================== */

	/**
	 * Después de actualizar un post.
	 *
	 * @param int     $post_id ID.
	 * @param WP_Post $after   Post nuevo.
	 * @param WP_Post $before  Post anterior.
	 */
	public static function on_post_updated( $post_id, $after, $before ) {
		if ( ! in_array( $before->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return; // Autoguardados del editor: no son cambios reales.
		}
		if ( 'auto-draft' === $before->post_status ) {
			return; // Es la primera publicación: lo maneja on_transition_status().
		}

		$tracked = self::tracked_fields();
		foreach ( self::$post_field_map as $post_field => $key ) {
			if ( isset( $tracked[ $key ] ) && $before->$post_field != $after->$post_field ) { // phpcs:ignore Universal.Operators.StrictComparisons
				self::record( $post_id, $key, $before->$post_field, $after->$post_field );
			}
		}
	}

	/* =====================================================================
	 * (c) Metadatos
	 * ===================================================================== */

	/**
	 * Antes de actualizar un meta (el valor viejo aún está en la BD).
	 *
	 * @param int    $meta_id   ID del meta.
	 * @param int    $object_id ID del post.
	 * @param string $meta_key  Clave.
	 * @param mixed  $value     Valor nuevo.
	 */
	public static function on_update_meta( $meta_id, $object_id, $meta_key, $value ) {
		if ( ! isset( self::$meta_map[ $meta_key ] ) || ! self::is_product( $object_id ) ) {
			return;
		}
		$old = get_post_meta( $object_id, $meta_key, true );
		self::record( $object_id, self::$meta_map[ $meta_key ], $old, $value );
	}

	/**
	 * Después de agregar un meta que no existía.
	 *
	 * @param int    $meta_id   ID del meta.
	 * @param int    $object_id ID del post.
	 * @param string $meta_key  Clave.
	 * @param mixed  $value     Valor.
	 */
	public static function on_added_meta( $meta_id, $object_id, $meta_key, $value ) {
		if ( ! isset( self::$meta_map[ $meta_key ] ) || ! self::is_product( $object_id ) ) {
			return;
		}
		self::record( $object_id, self::$meta_map[ $meta_key ], '', $value );
	}

	/**
	 * Antes de borrar un meta (ej. quitar la imagen destacada).
	 *
	 * @param array  $meta_ids  IDs.
	 * @param int    $object_id ID del post.
	 * @param string $meta_key  Clave.
	 * @param mixed  $value     Valor.
	 */
	public static function on_delete_meta( $meta_ids, $object_id, $meta_key, $value ) {
		if ( ! isset( self::$meta_map[ $meta_key ] ) || ! self::is_product( $object_id ) ) {
			return;
		}
		$old = get_post_meta( $object_id, $meta_key, true );
		self::record( $object_id, self::$meta_map[ $meta_key ], $old, '' );
	}

	/* =====================================================================
	 * (d) Stock por pedidos
	 * ===================================================================== */

	/**
	 * Antes de que WooCommerce cambie el stock con SQL directo.
	 * Se registra antes = después = stock actual; on_after_set_stock() pone el "después" real.
	 *
	 * @param WC_Product $product Producto.
	 */
	public static function on_before_set_stock( $product ) {
		$id    = $product->get_id();
		$stock = get_post_meta( $id, '_stock', true );
		self::record( $id, 'stock_quantity', $stock, $stock );
	}

	/**
	 * Después del cambio de stock. Se lee de la BD (WooCommerce limpia la caché).
	 *
	 * @param WC_Product $product Producto.
	 */
	public static function on_after_set_stock( $product ) {
		$id = $product->get_id();
		wp_cache_delete( $id, 'post_meta' );
		self::record( $id, 'stock_quantity', null, get_post_meta( $id, '_stock', true ), true );
	}

	/**
	 * Marca que estamos descontando stock por un pedido (para source = order).
	 * Es un filtro: devuelve $can sin tocarlo.
	 *
	 * @param bool     $can   Valor original.
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	public static function on_order_reduce( $can, $order ) {
		if ( $can && $order instanceof WC_Order ) {
			/* translators: %s: número de pedido */
			self::$order_ctx = sprintf( __( 'Pedido #%s (venta)', 'solu-product-log-history' ), $order->get_order_number() );
		}
		return $can;
	}

	/**
	 * Igual que on_order_reduce() pero cuando se devuelve stock (cancelación / reembolso).
	 *
	 * @param bool     $can   Valor original.
	 * @param WC_Order $order Pedido.
	 * @return bool
	 */
	public static function on_order_restore( $can, $order ) {
		if ( $can && $order instanceof WC_Order ) {
			/* translators: %s: número de pedido */
			self::$order_ctx = sprintf( __( 'Pedido #%s (devolución de stock)', 'solu-product-log-history' ), $order->get_order_number() );
		}
		return $can;
	}

	/** Limpia el contexto de pedido cuando WooCommerce termina. */
	public static function clear_order_ctx() {
		self::$order_ctx = null;
	}

	/* =====================================================================
	 * (e) Ciclo de vida
	 * ===================================================================== */

	/**
	 * Detecta la creación: un post que pasa de "nuevo"/"auto-draft" a cualquier estado real.
	 *
	 * @param string  $new_status Estado nuevo.
	 * @param string  $old_status Estado anterior.
	 * @param WP_Post $post       Post.
	 */
	public static function on_transition_status( $new_status, $old_status, $post ) {
		if ( ! in_array( $post->post_type, self::POST_TYPES, true ) ) {
			return;
		}
		if ( in_array( $old_status, array( 'new', 'auto-draft' ), true ) && ! in_array( $new_status, array( 'new', 'auto-draft', 'inherit', 'trash' ), true ) ) {
			/*
			 * Autoguardado: al escribir el título de un producto nuevo, WordPress
			 * lo guarda solo como borrador (auto-draft → draft) en segundo plano.
			 * NO es la creación "real": se marca como pendiente y la fila "Creado"
			 * se escribe en el primer guardado del usuario (ver flush()).
			 * Así un producto nuevo genera UNA fila y no "Creado" + "Actualizado".
			 */
			if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
				update_post_meta( $post->ID, self::PENDING_CREATE_META, 1 );
				return;
			}
			self::set_action( $post->ID, 'created' );
		}
	}

	/**
	 * Antes de enviar a la papelera.
	 *
	 * @param int $post_id ID.
	 */
	public static function on_trash( $post_id ) {
		if ( self::is_product( $post_id ) ) {
			self::set_action( $post_id, 'trashed' );
		}
	}

	/**
	 * Después de restaurar desde la papelera.
	 *
	 * @param int $post_id ID.
	 */
	public static function on_untrash( $post_id ) {
		if ( self::is_product( $post_id ) ) {
			self::set_action( $post_id, 'restored' );
		}
	}

	/**
	 * Antes de borrar definitivamente. Se toma la "foto" del producto AHORA,
	 * porque al final de la petición ya no existirá.
	 *
	 * @param int $post_id ID.
	 */
	public static function on_before_delete( $post_id ) {
		if ( self::is_product( $post_id ) ) {
			self::set_action( $post_id, 'deleted' );
		}
	}

	/* =====================================================================
	 * BUFFER
	 * ===================================================================== */

	/**
	 * Asegura que exista la entrada del producto en el buffer y toma la
	 * "foto" de sus datos (ID, SKU, nombre...) y del origen del cambio.
	 *
	 * @param int $id ID del producto.
	 */
	private static function touch( $id ) {
		$id = (int) $id;
		if ( isset( self::$buffer[ $id ] ) ) {
			return;
		}
		$source = self::detect_source();

		self::$buffer[ $id ] = array(
			'action'     => 'updated',
			'changes'    => array(),
			'info'       => self::product_info( $id ),
			'source'     => $source[0],
			'source_ref' => $source[1],
		);
	}

	/**
	 * Agrega o fusiona un cambio en el buffer.
	 *
	 * Regla de fusión: el primer "antes" que se vio es el bueno (es el valor
	 * original al inicio de la petición); el "después" siempre se reemplaza.
	 *
	 * @param int    $id         ID del producto.
	 * @param string $key        Clave del campo.
	 * @param mixed  $before     Valor anterior.
	 * @param mixed  $after      Valor nuevo.
	 * @param bool   $after_only Solo actualizar "después" si el campo ya existe.
	 */
	public static function record( $id, $key, $before, $after, $after_only = false ) {
		$tracked = self::tracked_fields();
		if ( ! isset( $tracked[ $key ] ) ) {
			return;
		}
		self::touch( $id );

		$after = self::normalize( $key, $after );

		if ( isset( self::$buffer[ $id ]['changes'][ $key ] ) ) {
			self::$buffer[ $id ]['changes'][ $key ]['after'] = $after;
		} elseif ( ! $after_only ) {
			self::$buffer[ $id ]['changes'][ $key ] = array(
				'before' => self::normalize( $key, $before ),
				'after'  => $after,
			);
		}
	}

	/**
	 * Cambia la acción de un producto en el buffer (gana la de mayor prioridad).
	 *
	 * @param int    $id     ID.
	 * @param string $action Acción.
	 */
	private static function set_action( $id, $action ) {
		self::touch( $id );
		$current = self::$buffer[ $id ]['action'];
		if ( self::$action_priority[ $action ] > self::$action_priority[ $current ] ) {
			self::$buffer[ $id ]['action'] = $action;
		}
		// Si se borra, tomamos la foto AHORA (al final de la petición ya no existirá):
		// datos del producto + últimos valores (antes = valor, después = vacío).
		if ( 'deleted' === $action ) {
			self::$buffer[ $id ]['info']  = self::product_info( $id );
			self::$buffer[ $id ]['final'] = self::snapshot( $id, true );
		}
	}

	/**
	 * Escribe el buffer en la base de datos. Se ejecuta en 'shutdown'.
	 */
	public static function flush() {
		if ( empty( self::$buffer ) ) {
			return;
		}

		$buffer       = self::$buffer;
		self::$buffer = array(); // Vaciar antes por si algo vuelve a llamar a flush().

		// Los autoguardados nunca generan filas (ver on_transition_status()).
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}

		$user       = wp_get_current_user();
		$user_id    = $user && $user->exists() ? (int) $user->ID : 0;
		$log_system = (bool) Solu_PLH_Settings::get( 'log_system' );

		if ( ! $user_id && ! $log_system ) {
			return;
		}

		foreach ( $buffer as $id => $entry ) {
			$action = $entry['action'];
			$post   = get_post( $id );

			// Borradores automáticos ("Añadir nuevo" sin guardar): no interesan.
			if ( $post && 'auto-draft' === $post->post_status && 'deleted' !== $action ) {
				continue;
			}

			// ¿Se creó antes por autoguardado? Entonces este primer guardado real es la creación.
			if ( $post && get_post_meta( $id, self::PENDING_CREATE_META, true ) ) {
				delete_post_meta( $id, self::PENDING_CREATE_META );
				if ( 'updated' === $action ) {
					$action = 'created';
				}
			}

			if ( 'created' === $action ) {
				$changes = self::snapshot( $id );
			} elseif ( 'deleted' === $action ) {
				// Ignoramos los "cambios" de metadatos que WordPress borra junto con el post.
				$changes = isset( $entry['final'] ) ? $entry['final'] : array();
			} else {
				// Quitar campos que terminaron igual que al inicio.
				$changes = array();
				foreach ( $entry['changes'] as $key => $pair ) {
					if ( wp_json_encode( $pair['before'] ) !== wp_json_encode( $pair['after'] ) ) {
						$changes[ $key ] = $pair;
					}
				}
				if ( 'updated' === $action && empty( $changes ) ) {
					continue; // Se guardó sin cambiar nada.
				}
			}

			// Datos del producto: si aún existe se refrescan (ej. nombre nuevo).
			$info = ( $post && 'deleted' !== $action ) ? self::product_info( $id ) : $entry['info'];

			$row = array(
				'product_id'     => $id,
				'parent_id'      => $info['parent_id'],
				'product_type'   => $info['type'],
				'product_sku'    => $info['sku'],
				'product_name'   => $info['name'],
				'product_url'    => $info['url'],
				'user_id'        => $user_id,
				'user_login'     => $user_id ? $user->user_login : '',
				'user_display'   => $user_id ? $user->display_name : '',
				'action'         => $action,
				'source'         => $entry['source'],
				'source_ref'     => $entry['source_ref'],
				'fields_changed' => implode( ',', array_keys( $changes ) ),
				'changes'        => wp_json_encode( $changes ),
				'ip_address'     => self::ip_address(),
				'created_at'     => current_time( 'mysql' ),
			);

			/**
			 * Filtro para modificar o cancelar un registro antes de guardarlo.
			 * Devuelve false para no guardarlo.
			 *
			 * @param array|false $row     Fila a insertar.
			 * @param array       $changes Cambios decodificados.
			 */
			$row = apply_filters( 'solu_plh_before_insert', $row, $changes );
			if ( $row ) {
				Solu_PLH_Repository::insert( $row );
			}
		}
	}

	/* =====================================================================
	 * UTILIDADES
	 * ===================================================================== */

	/**
	 * Campos que se registran = todos los conocidos − los ignorados en Ajustes.
	 * Filtro `solu_plh_tracked_fields` para agregar/quitar por código.
	 *
	 * @return array [ clave => etiqueta ]
	 */
	public static function tracked_fields() {
		static $fields = null;
		if ( null === $fields ) {
			$fields = Solu_PLH_Formatter::field_labels();
			foreach ( (array) Solu_PLH_Settings::get( 'ignored_fields' ) as $ignored ) {
				unset( $fields[ $ignored ] );
			}
			$fields = apply_filters( 'solu_plh_tracked_fields', $fields );
		}
		return $fields;
	}

	/**
	 * ¿El ID es un producto o variación?
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	private static function is_product( $id ) {
		$id = (int) $id;
		if ( ! isset( self::$type_cache[ $id ] ) ) {
			self::$type_cache[ $id ] = (string) get_post_type( $id );
		}
		return in_array( self::$type_cache[ $id ], self::POST_TYPES, true );
	}

	/**
	 * "Foto" de los datos identificativos del producto: ID, SKU, nombre, padre, tipo, URL.
	 * Estos datos se copian en cada fila para que el historial siga siendo legible
	 * aunque el producto cambie de nombre o se elimine.
	 *
	 * @param int $id ID.
	 * @return array
	 */
	private static function product_info( $id ) {
		$info = array(
			'name'      => '',
			'sku'       => '',
			'parent_id' => 0,
			'type'      => '',
			'url'       => '',
		);

		$product = function_exists( 'wc_get_product' ) ? wc_get_product( $id ) : null;
		if ( $product ) {
			$info['name']      = $product->get_name();
			$info['sku']       = (string) $product->get_sku();
			$info['parent_id'] = (int) $product->get_parent_id();
			$info['type']      = $product->get_type();
			$info['url']       = (string) $product->get_permalink();
		} elseif ( $post = get_post( $id ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			$info['name']      = $post->post_title;
			$info['sku']       = (string) get_post_meta( $id, '_sku', true );
			$info['parent_id'] = (int) $post->post_parent;
			$info['type']      = 'product_variation' === $post->post_type ? 'variation' : '';
			$info['url']       = (string) get_permalink( $id );
		}
		return $info;
	}

	/**
	 * Valores clave del producto. Se usa:
	 *   - al CREAR  → antes = '', después = valor  (valores iniciales)
	 *   - al BORRAR → antes = valor, después = ''  (últimos valores conocidos)
	 *
	 * @param int  $id        ID.
	 * @param bool $as_before true = poner el valor en "antes" (borrado).
	 * @return array
	 */
	private static function snapshot( $id, $as_before = false ) {
		$product = wc_get_product( $id );
		if ( ! $product ) {
			return array();
		}
		$fields = apply_filters(
			'solu_plh_initial_snapshot_fields',
			array( 'name', 'sku', 'regular_price', 'sale_price', 'stock_quantity', 'stock_status', 'status', 'category_ids', 'image_id' )
		);

		$snapshot = array();
		foreach ( $fields as $key ) {
			$getter = 'get_' . $key;
			if ( ! is_callable( array( $product, $getter ) ) ) {
				continue;
			}
			$value = self::normalize( $key, $product->$getter() );
			// Se omiten los valores vacíos (incluido 0: "sin imagen", "sin clase").
			if ( '' !== $value && array() !== $value && 0 !== $value ) {
				$snapshot[ $key ] = $as_before
					? array( 'before' => $value, 'after' => '' )
					: array( 'before' => '', 'after' => $value );
			}
		}
		return $snapshot;
	}

	/**
	 * Normaliza un valor para que la comparación antes/después sea justa.
	 *
	 * Ejemplos de "falsos cambios" que esto evita:
	 *   '899.00' vs '899'     (precios)
	 *   array('3','5') vs array(5,3)  (categorías: el orden no importa)
	 *   'yes' vs true         (booleanos)
	 *   "\r\n" vs "\n"        (saltos de línea del editor)
	 *
	 * @param string $key   Campo.
	 * @param mixed  $value Valor crudo.
	 * @return mixed Valor normalizado (string, int o array).
	 */
	public static function normalize( $key, $value ) {
		// Fechas de WooCommerce.
		if ( $value instanceof WC_DateTime ) {
			return $value->date( 'Y-m-d H:i:s' );
		}

		switch ( $key ) {
			case 'regular_price':
			case 'sale_price':
			case 'weight':
			case 'length':
			case 'width':
			case 'height':
				return ( null === $value || '' === $value ) ? '' : (string) wc_format_decimal( $value, false, true );

			case 'stock_quantity':
			case 'low_stock_amount':
				return ( null === $value || '' === $value ) ? '' : (string) wc_stock_amount( $value );

			case 'image_id':
			case 'menu_order':
				return (int) $value;

			case 'shipping_class_id':
				/*
				 * "Sin clase de envío" llega del formulario como -1 y WooCommerce lo
				 * convierte en 1 con absint(). El ID 1 no es una clase de envío (es la
				 * categoría "Sin categoría"), así que WooCommerce no guarda nada y en
				 * cada guardado aparecía un cambio falso 0 → 1. Cualquier ID que no sea
				 * una clase de envío real se trata como 0 (sin clase).
				 */
				$value = (int) $value;
				return ( $value > 0 && term_exists( $value, 'product_shipping_class' ) ) ? $value : 0;

			case 'featured':
			case 'manage_stock':
			case 'sold_individually':
			case 'reviews_allowed':
			case 'virtual':
			case 'downloadable':
				return wc_string_to_bool( $value ) ? 'yes' : 'no';

			case 'gallery_image_ids':
				// El orden de la galería SÍ importa: no se ordena.
				return self::id_list( $value, false );

			case 'category_ids':
			case 'tag_ids':
			case 'upsell_ids':
			case 'cross_sell_ids':
				return self::id_list( $value, true );

			case 'attributes':
				return self::normalize_attributes( $value );

			case 'default_attributes':
				$value = is_array( $value ) ? $value : array();
				ksort( $value );
				return array_map( 'strval', $value );
		}

		if ( null === $value ) {
			return '';
		}
		if ( is_scalar( $value ) ) {
			return str_replace( "\r\n", "\n", (string) $value );
		}
		return $value;
	}

	/**
	 * Convierte "1,2,3" o array mixto en array de enteros.
	 *
	 * @param mixed $value Valor.
	 * @param bool  $sort  Ordenar.
	 * @return int[]
	 */
	private static function id_list( $value, $sort ) {
		if ( is_string( $value ) ) {
			$value = '' === $value ? array() : explode( ',', $value );
		}
		$ids = array_values( array_filter( array_map( 'intval', (array) $value ) ) );
		if ( $sort ) {
			sort( $ids );
		}
		return $ids;
	}

	/**
	 * Atributos: WC_Product_Attribute[] → [ 'Color' => 'Rojo, Azul' ].
	 * Para variaciones llega un array simple [ 'pa_color' => 'rojo' ].
	 *
	 * @param mixed $value Valor.
	 * @return array
	 */
	private static function normalize_attributes( $value ) {
		$out = array();
		foreach ( (array) $value as $slug => $attr ) {
			if ( $attr instanceof WC_Product_Attribute ) {
				$options = $attr->get_options();
				if ( $attr->is_taxonomy() ) {
					$names = array();
					foreach ( $options as $term_id ) {
						$term    = get_term( $term_id );
						$names[] = ( $term && ! is_wp_error( $term ) ) ? $term->name : (string) $term_id;
					}
					$options = $names;
				}
				$out[ wc_attribute_label( $attr->get_name() ) ] = implode( ', ', $options );
			} else {
				$out[ (string) $slug ] = is_array( $attr ) ? implode( ', ', $attr ) : (string) $attr;
			}
		}
		ksort( $out );
		return $out;
	}

	/**
	 * Detecta desde dónde se hizo el cambio.
	 *
	 * @return array [ source, source_ref ]
	 */
	private static function detect_source() {
		// phpcs:disable WordPress.Security.NonceVerification
		$ajax_action = isset( $_REQUEST['action'] ) ? sanitize_key( wp_unslash( $_REQUEST['action'] ) ) : '';

		if ( self::$order_ctx ) {
			return array( 'order', self::$order_ctx );
		}
		if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) {
			$route = isset( $GLOBALS['wp']->query_vars['rest_route'] ) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '';
			return array( 'rest_api', $route );
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return array( 'cli', '' );
		}
		if ( wp_doing_cron() ) {
			return array( 'cron', '' );
		}
		if ( wp_doing_ajax() && 'inline-save' === $ajax_action ) {
			return array( 'quick_edit', '' );
		}
		if ( isset( $_REQUEST['bulk_edit'] ) ) {
			return array( 'bulk_edit', '' );
		}
		if ( wp_doing_ajax() && 'woocommerce_do_ajax_product_import' === $ajax_action ) {
			return array( 'import', '' );
		}
		if ( wp_doing_ajax() && 'woocommerce_save_variations' === $ajax_action ) {
			return array( 'editor', __( 'Variaciones', 'solu-product-log-history' ) );
		}
		if ( is_admin() ) {
			return array( 'editor', '' );
		}
		// phpcs:enable
		return array( 'frontend', '' );
	}

	/**
	 * IP del usuario. Por defecto REMOTE_ADDR (la única no falsificable).
	 * Si el sitio está detrás de Cloudflare/proxy, usar el filtro `solu_plh_ip_address`.
	 *
	 * @return string
	 */
	private static function ip_address() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip = (string) apply_filters( 'solu_plh_ip_address', $ip );
		return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '';
	}
}
