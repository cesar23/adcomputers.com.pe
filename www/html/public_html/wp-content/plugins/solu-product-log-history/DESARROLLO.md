# Solu Product Log History — Documento de desarrollo

**Versión:** 2.1.3
**Autor:** César Auris
**Requisitos:** WordPress 6.0+, WooCommerce 7.0+, PHP 7.4+
**Tabla:** `wp_solu_product_log_history`

Plugin que guarda un **historial de cambios de los productos de WooCommerce**: quién cambió qué, cuándo, desde dónde, cuál era el valor anterior y cuál es el nuevo. Cada registro identifica el producto por **ID, SKU y nombre**.

El historial es de **solo lectura**. Borrar registros (por mes, por rango de meses o todo) solo lo pueden hacer los administradores y siempre con la **contraseña interna**.

---

## 1. Historial de versiones

**2.1.3**
- Corregido: **"Clase de envío: vacío → Sin categoría"** aparecía en cada guardado sin haberla tocado. El formulario envía "sin clase" como `-1`, WooCommerce lo convierte en `1` con `absint()`, y el ID 1 es la categoría "Sin categoría", no una clase de envío. Ahora cualquier ID que no sea una clase de envío real se trata como 0, y se muestra "Sin clase de envío".
- Corregido: la fila "Creado" mostraba **"Imagen destacada: vacío → vacío"** cuando el producto no tenía imagen. Los valores 0 ya no se incluyen en los valores iniciales.
- Mejora: si un texto pasa de vacío a tener contenido (o al revés), se muestra "vacío" y el texto en lugar de un diff.

**2.1.2**
- Corregido: al crear un producto salían **2 filas** ("Creado" + "Actualizado"). La causa era el autoguardado de WordPress, que guarda el producto nuevo como borrador en segundo plano. Ahora el autoguardado no se registra, y la fila "Creado" se escribe en el primer guardado del usuario (ver §4.2 e).

**2.1.1**
- Nuevo origen `api_sync` ("API Sync (api_rest_sync)"): son los registros que escribe la API externa `api_rest_sync` (ver §14).

**2.1.0**
- Pantalla **Borrar registros**: borrar un mes, un rango de meses o todo el historial.
- **Contraseña interna** obligatoria para borrar y para cambiar la retención automática. La inicial es `cesar`, se guarda como hash y se puede cambiar en Ajustes.
- Bloqueo de 15 minutos tras 5 contraseñas incorrectas.
- **Auditoría de borrados**: quién borró, qué, cuántos registros, cuándo y desde qué IP (incluye intentos fallidos, la retención automática y los cambios de contraseña).
- Se quitó el botón "Vaciar historial" de la página principal: ahora la página es solo de lectura.
- Se eliminó todo lo relacionado con la tabla anterior: la constante, la migración, los botones de mantenimiento y los avisos.

**2.0.0**
- Versión inicial de `solu-product-log-history` con la tabla `wp_solu_product_log_history`.

---

## 2. Estructura de archivos

```
solu-product-log-history/
├── solu-product-log-history.php        Bootstrap: constantes, require, activación, arranque
├── uninstall.php                       Borra tabla y opciones al eliminar el plugin
├── DESARROLLO.md                       Este documento
├── assets/admin/
│   ├── plh-admin.css                   Estilos (prefijo .plh-)
│   └── plh-admin.js                    "Ver detalle" y confirmaciones (sin jQuery)
├── includes/
│   ├── class-plh-plugin.php            Singleton: conecta todo, carga admin
│   ├── class-plh-installer.php         Crear tabla (dbDelta), valores iniciales, cron
│   ├── class-plh-repository.php        ÚNICO acceso a la tabla (insert, query, borrar, auditoría)
│   ├── class-plh-tracker.php           Captura de cambios (hooks + buffer + flush)
│   ├── class-plh-formatter.php         Etiquetas y formato legible (HTML y texto)
│   ├── class-plh-settings.php          Opción solu_plh_settings, acceso y contraseña interna
│   ├── class-plh-logger.php            Trazas de depuración
│   └── admin/
│       ├── class-plh-admin.php         Menú, página principal (solo lectura)
│       ├── class-plh-list-table.php    Tabla (WP_List_Table) + fila de detalle
│       ├── class-plh-metabox.php       "Historial de este producto" en la ficha
│       ├── class-plh-settings-page.php Ajustes + cambio de contraseña interna
│       ├── class-plh-delete-page.php   Borrar registros (mes / rango / todo) + auditoría
│       └── class-plh-export.php        Exportación CSV
└── languages/                          Traducciones (.po/.mo)
```

**Convenciones**

- Prefijo de clases: `Solu_PLH_`. Prefijo de opciones, hooks y acciones: `solu_plh_`. Clases CSS: `.plh-`.
- Text domain: `solu-product-log-history`.
- Ninguna función global, para evitar choques de nombres con otros plugins.
- Toda consulta SQL pasa por `Solu_PLH_Repository` y usa `$wpdb->prepare()`.

---

## 3. Base de datos

### Tabla `wp_solu_product_log_history`

Una fila = **un evento** (un guardado de un producto en una petición).

| Columna | Tipo | Descripción |
|---|---|---|
| `id` | bigint PK | ID del registro |
| `product_id` | bigint | **ID del producto** (o de la variación) |
| `parent_id` | bigint | ID del producto padre si es variación; 0 si no |
| `product_type` | varchar(30) | `simple`, `variable`, `variation`… |
| `product_sku` | varchar(100) | **SKU** en el momento del cambio |
| `product_name` | varchar(255) | **Nombre** en el momento del cambio |
| `product_url` | text | Enlace al producto |
| `user_id` | bigint | Usuario (0 = sistema) |
| `user_login` | varchar(60) | Login |
| `user_display` | varchar(250) | Nombre visible |
| `action` | varchar(20) | `created` · `updated` · `trashed` · `restored` · `deleted` |
| `source` | varchar(30) | `editor` · `quick_edit` · `bulk_edit` · `rest_api` · `import` · `order` · `cron` · `cli` · `frontend` · `api_sync` |
| `source_ref` | varchar(100) | Detalle del origen, p. ej. `Pedido #1043 (venta)` o la ruta REST |
| `fields_changed` | text | Claves separadas por coma: `regular_price,stock_quantity` |
| `changes` | longtext | JSON `{campo: {before, after}}` |
| `ip_address` | varchar(45) | IP (IPv4/IPv6) |
| `created_at` | datetime | Fecha en la zona horaria de WordPress |

**Por qué se copian ID, SKU y nombre en cada fila:** así el historial sigue siendo legible aunque el producto cambie de nombre o se elimine. La búsqueda funciona por cualquiera de los tres.

**Por qué existe `fields_changed`:** permite filtrar por campo con `FIND_IN_SET('regular_price', fields_changed)` sin decodificar JSON. Funciona en cualquier MySQL o MariaDB.

**Por qué `LONGTEXT` y no `JSON`:** compatibilidad con MySQL 5.6 y con MariaDB antiguas.

### Ejemplo de `changes`

```json
{
  "name":           { "before": "Monitor LG 27GS65F", "after": "Monitor LG 27GS65F -2" },
  "regular_price":  { "before": "899", "after": "849" },
  "stock_quantity": { "before": "12",  "after": "10" },
  "category_ids":   { "before": [3],   "after": [3, 5] },
  "image_id":       { "before": 55,    "after": 0 }
}
```

### Opciones (`wp_options`)

| Opción | Contenido |
|---|---|
| `solu_plh_settings` | Array de ajustes (ver §7) |
| `solu_plh_db_version` | Versión de instalación (si cambia, se vuelve a ejecutar la activación) |
| `solu_plh_delete_pass` | **Hash** de la contraseña interna (nunca texto plano) |
| `solu_plh_delete_log` | Auditoría de borrados (máximo 30 entradas, ver §13.4) |

Opción de usuario: `solu_plh_per_page` (Opciones de pantalla).
Transients: `solu_plh_pw_fail_{usuario}` (intentos fallidos) y `solu_plh_msg_{usuario}` (mensaje tras redirección).

---

## 4. Cómo se capturan los cambios (`class-plh-tracker.php`)

### 4.1 Diagrama

```
 Usuario / pedido / API
          │
          ▼
 ┌───────────────────────────────────────────────────────────┐
 │ HOOKS                                                     │
 │ (a) woocommerce_before_product[_variation]_object_save    │──┐
 │ (b) post_updated                                          │──┤
 │ (c) update_post_meta / added_post_meta / delete_post_meta │──┤ record()
 │ (d) woocommerce_[product|variation]_[before_]set_stock    │──┤
 │ (e) transition_post_status / wp_trash_post /              │──┤ set_action()
 │     untrashed_post / before_delete_post                   │  │
 └───────────────────────────────────────────────────────────┘  │
                                                                ▼
                         ┌─────────────────────────────────────────┐
                         │ BUFFER en memoria (por product_id)      │
                         │  action, changes{campo:{before,after}}, │
                         │  info{ID,SKU,nombre…}, source           │
                         └─────────────────────────────────────────┘
                                                                │ shutdown
                                                                ▼
                         flush(): descarta campos sin cambio real
                                  → 1 fila por producto → Repository::insert()
```

### 4.2 Cada hook y por qué existe

**(a) `woocommerce_before_product_object_save`** — fuente principal.
Antes de guardar, el objeto `WC_Product` tiene los valores originales en `get_data()` y los nuevos en `get_changes()`. Con esto se capturan todos los campos de la API de WooCommerce, vengan del editor, de la edición rápida o masiva, de la API REST, del importador o de cualquier plugin que use `$product->save()`.

**(b) `post_updated`** — título, contenido, extracto, estado, slug y orden.
En el editor clásico, WordPress hace `wp_update_post()` **antes** de que WooCommerce cargue el producto. Cuando se ejecuta (a), el título nuevo ya está en la base de datos y no aparece como cambio. Por eso se compara aquí `post_before` contra `post_after`.

**(c) Metadatos** — `_thumbnail_id`, `_product_image_gallery`, `_regular_price`, `_sale_price`, `_sku`, `_stock`, `_stock_status`.
Es una red de seguridad para el código que llama `update_post_meta()` directamente. También es la forma fiable de detectar la imagen destacada: WordPress guarda `_thumbnail_id` antes de que se ejecuten los demás hooks del producto.

**(d) Stock por pedidos** — WooCommerce descuenta stock con **SQL directo** (`update_product_stock`), sin pasar por `save()` ni por `update_post_meta()`. El hook `before_set_stock` toma el valor anterior y `set_stock` el nuevo. Los filtros `woocommerce_can_reduce_order_stock` y `woocommerce_can_restore_order_stock` se usan solo para saber el número de pedido (devuelven el valor sin tocarlo).

**(e) Ciclo de vida**
- **Creado:** `transition_post_status` de `new`/`auto-draft` a cualquier estado real. Se guarda una "foto" de los valores iniciales (nombre, SKU, precio, stock, estado, categorías e imagen).
  - **Autoguardado:** al escribir el título de un producto nuevo, WordPress lo guarda solo como borrador (`auto-draft → draft`) con `DOING_AUTOSAVE`. Esa transición **no** se registra: se pone el meta temporal `_solu_plh_pending_create = 1`.
  - En el primer guardado real ("Guardar borrador" o "Publicar"), `flush()` ve ese meta, convierte el `updated` en `created` y borra el meta. Resultado: **una sola fila "Creado"** con los valores finales.
- **Papelera / restaurado:** `wp_trash_post` y `untrashed_post`.
- **Eliminado:** `before_delete_post`. La foto se toma **en ese momento** porque al final de la petición el producto ya no existe.

### 4.3 Reglas del buffer

1. **Una entrada por `product_id`.** En una edición masiva cada producto guarda solo sus propios cambios.
2. **Fusión de duplicados.** Si el mismo campo llega por (a) y por (c), se conserva el **primer "antes"** (el valor original) y el **último "después"**.
3. **Prioridad de acción:** `deleted` > `trashed` > `restored` > `created` > `updated`.
4. **En `flush()`:**
   - Se descartan los campos cuyo antes y después normalizados son iguales.
   - Un `updated` sin cambios no se guarda.
   - Los `auto-draft` (pantalla "Añadir nuevo" sin guardar) se ignoran.
   - Las peticiones de autoguardado (`DOING_AUTOSAVE`) no escriben filas.
   - Si `log_system` está apagado, se ignoran los cambios sin usuario.

### 4.4 Normalización (evita falsos cambios)

`Solu_PLH_Tracker::normalize()` convierte los valores antes de compararlos:

| Caso | Ejemplo | Resultado |
|---|---|---|
| Precios y medidas | `'899.00'` vs `'899'` | `'899'` (`wc_format_decimal` sin ceros) |
| Stock | `12` vs `'12'` | `'12'` |
| Booleanos | `true` vs `'yes'` | `'yes'` |
| Categorías, etiquetas, upsells | `['5','3']` vs `[3,5]` | `[3,5]` (ordenado) |
| Galería | `'1,2'` | `[1,2]` (**sin** ordenar: el orden importa) |
| Fechas | `WC_DateTime` | `'Y-m-d H:i:s'` |
| Clase de envío | `-1`, `1` u otro ID que no sea de `product_shipping_class` | `0` (sin clase) |
| Atributos | `WC_Product_Attribute[]` | `['Color' => 'Rojo, Azul']` |
| Textos | `"\r\n"` vs `"\n"` | `"\n"` |

### 4.5 Detección del origen

En orden de prioridad (`detect_source()`):

1. Contexto de pedido activo → `order`
2. `REST_REQUEST` → `rest_api` (guarda la ruta en `source_ref`)
3. `WP_CLI` → `cli`
4. `wp_doing_cron()` → `cron`
5. AJAX `inline-save` → `quick_edit`
6. `$_REQUEST['bulk_edit']` → `bulk_edit`
7. AJAX `woocommerce_do_ajax_product_import` → `import`
8. AJAX `woocommerce_save_variations` → `editor` (ref. "Variaciones")
9. `is_admin()` → `editor`
10. Cualquier otro caso → `frontend`

---

## 5. Campos registrados

Definidos en `Solu_PLH_Formatter::field_labels()`. Las claves son las mismas que los getters de `WC_Product` (`get_<clave>()`).

| Grupo | Claves |
|---|---|
| Identificación | `name`, `sku`, `global_unique_id`, `slug`, `status`, `catalog_visibility`, `featured` |
| Contenido | `description`, `short_description`, `purchase_note` |
| Precio | `regular_price`, `sale_price`, `date_on_sale_from`, `date_on_sale_to`, `tax_status`, `tax_class` |
| Inventario | `manage_stock`, `stock_quantity`, `stock_status`, `backorders`, `low_stock_amount`, `sold_individually` |
| Envío | `weight`, `length`, `width`, `height`, `shipping_class_id` |
| Organización | `category_ids`, `tag_ids`, `attributes`, `default_attributes`, `upsell_ids`, `cross_sell_ids` |
| Imágenes | `image_id`, `gallery_image_ids` |
| Otros | `virtual`, `downloadable`, `reviews_allowed`, `menu_order` |

No se registran a propósito `date_modified`, `total_sales`, `rating_counts`, `average_rating`, `review_count` ni `price`. Este último es un campo derivado: ya se registran `regular_price` y `sale_price`.

**Para agregar un campo nuevo:** basta con añadirlo a `field_labels()` (o con el filtro `solu_plh_field_labels`). Si es una propiedad de `WC_Product`, el hook (a) lo captura automáticamente. Si es un meta propio (por ejemplo, de ACF), hay que agregarlo también a `$meta_map` en el tracker.

---

## 6. Interfaz de administración

### 6.1 Página principal — *Historial productos*

`wp-admin/admin.php?page=solu-product-log-history`

- **Tarjetas:** cambios hoy, productos modificados (7 días), cambios de precio (7 días), usuarios activos (7 días).
- **Filtros:** usuario (todos los que aparecen en el historial, incluido "Sistema"), acción, campo, origen, rango de fechas.
- **Búsqueda:** por **ID exacto, SKU o nombre**. Un número busca por ID de producto o de padre, y también como texto en el SKU y el nombre.
- **Columnas:** Fecha · **ID** · **Producto** · **SKU** · Usuario · Acción · Origen · Campos cambiados. Se puede ordenar por fecha, ID, nombre, SKU, usuario y acción.
- **Ver detalle:** abre una tabla **Campo | Antes | Ahora** con:
  - diff resaltado para nombre y descripciones (`wp_text_diff`)
  - precios con moneda (`wc_price`), en rojo tachado el anterior y en verde el nuevo
  - categorías y etiquetas con las agregadas en verde y las quitadas en rojo
  - miniaturas de la imagen y la galería, marcando las quitadas, las agregadas y el cambio de orden
  - estados traducidos ("Hay existencias", "Agotado", "Publicado")
- **Filtro por producto** (`&product_id=170`): cabecera con imagen, nombre, ID y SKU. Incluye las variaciones del producto.
- **Exportar CSV**, **Borrar registros** y **Ajustes**: botones de la cabecera, solo para administradores.
- La página es de **solo lectura**: no tiene ningún botón para borrar.

### 6.2 Metabox

En *Productos → Editar*, en la barra lateral: los últimos 5 cambios y el enlace "Ver historial completo".

### 6.3 Enlace en la lista de productos

Al pasar el mouse sobre un producto en *Productos* aparece **Historial**.

### 6.4 Exportación CSV

- Respeta los filtros activos.
- **Una fila por campo cambiado**, con estas columnas: Registro, Fecha, ID producto, ID padre, SKU, Nombre, Usuario, Acción, Origen, Referencia, Campo, Antes, Después, IP.
- Usa separador `;` y BOM UTF-8, para que Excel en español lo abra bien sin configurar nada.
- Las celdas que empiezan con `= + - @` llevan un `'` delante, para evitar inyección de fórmulas.
- Lee la tabla en lotes de 500, así que funciona con historiales grandes.

### 6.5 Borrar registros

*Historial productos → Borrar registros* (`admin.php?page=solu-plh-delete`). Solo administradores con acceso.

- **Tarjetas:** registros totales, meses con registros, mes más antiguo.
- **Tabla "Registros por mes"**, para ver cuánto hay en cada mes antes de borrar.
- **Modos de borrado:**

| Modo | Qué borra | SQL |
|---|---|---|
| Un mes | Todo el mes elegido | `created_at >= 'AAAA-MM-01' AND < primer día del mes siguiente` |
| Rango de meses | Desde el mes inicial hasta el final, **ambos incluidos** (si se eligen al revés, se intercambian) | igual, con el primer día del mes inicial y el primer día del mes siguiente al final |
| Vaciar todo | Toda la tabla | `TRUNCATE` |

- Los selectores solo muestran meses que tienen registros, con su cantidad.
- **Siempre** se pide la contraseña interna, más una confirmación del navegador.
- Al terminar se muestra cuántos registros se borraron.
- **Auditoría:** cada borrado, intento fallido, cambio de retención y cambio de contraseña queda en `solu_plh_delete_log` (últimos 30). Esta auditoría **no se borra** al vaciar el historial.

Flujo de `Solu_PLH_Delete_Page::handle_delete()`:

```
permiso (user_can_manage) → nonce → verify_password() → borrar según modo → audit() → mensaje → redirección
                                         │
                                         └─ incorrecta: suma un intento, anota en la auditoría, no borra nada
```

---

## 7. Ajustes y permisos

*Historial productos → Ajustes*, guardados en `solu_plh_settings`:

| Clave | Por defecto | Descripción |
|---|---|---|
| `allowed_emails` | los 4 correos precargados | Si no está vacía, **solo** esos correos ven el historial |
| `allowed_roles` | `administrator`, `shop_manager` | Se usa si `allowed_emails` está vacía |
| `ignored_fields` | `[]` | Campos que no se registran |
| `log_system` | `1` | Registrar cambios sin usuario (pedidos, cron) |
| `retention_days` | `0` | Días a conservar (0 = siempre) |
| `per_page` | `20` | Registros por página |

**Regla de acceso** (`Solu_PLH_Settings::user_can_view()`):

```
puede ver = tiene "edit_products"
            Y ( lista de correos no vacía ? correo en la lista : rol en roles permitidos )
```

- Exportar, borrar y ajustes requieren además `manage_options`.
- **Si alguien se queda sin acceso:**
  - con WP-CLI: `wp option delete solu_plh_settings` (vuelve a los valores por defecto en la siguiente lectura)
  - o con el filtro `solu_plh_user_can_view`

### Contraseña interna

- La contraseña inicial es **`cesar`**. Al activar el plugin se guarda **solo su hash** (`wp_hash_password`) en `solu_plh_delete_pass`.
- Se pide para:
  - borrar registros (un mes, un rango o todo)
  - cambiar los **días de retención**, porque eso también borra registros. Si la contraseña es incorrecta, el resto de ajustes se guarda y la retención queda como estaba.
  - cambiar la propia contraseña, que pide la actual. La nueva debe tener al menos 4 caracteres.
- **Bloqueo:** 5 intentos fallidos bloquean al usuario 15 minutos (`MAX_ATTEMPTS`, `LOCK_MINUTES` en `Solu_PLH_Settings`).
- **Si se olvida la contraseña o hay que cambiarla por consola:** ver §13.
- Cambiar la contraseña desde Ajustes es lo recomendado, porque `cesar` aparece en el código del plugin.
- Desinstalar el plugin desde *Plugins → Borrar* elimina la tabla **sin** pedir la contraseña. Eso lo controla WordPress, y solo pueden hacerlo los administradores.

**Seguridad aplicada:**
- Todas las acciones de escritura van por `admin-post.php` con `check_admin_referer()` y verificación de permisos.
- Todas las consultas usan `prepare()`, y `orderby` pasa por una lista blanca.
- Toda la salida se escapa (`esc_html`, `esc_attr`, `esc_url`, `wp_kses_post`).

---

## 8. Instalación y desinstalación

### 8.1 Instalación

1. Sube el zip en *Plugins → Añadir nuevo → Subir plugin* y actívalo. Al activarse:
   - crea `wp_solu_product_log_history` con `dbDelta()`
   - precarga la lista de correos con acceso
   - guarda el hash de la contraseña interna inicial (`cesar`)
   - programa el cron diario `solu_plh_daily_purge`
2. Ve a *Historial productos → Ajustes* y **cambia la contraseña interna**.

### 8.2 Actualizaciones futuras

`Solu_PLH_Installer::maybe_upgrade()` se ejecuta en `admin_init`. Si `solu_plh_db_version` no coincide con `SOLU_PLH_DB_VERSION`, vuelve a ejecutar la activación (`dbDelta` + valores iniciales que falten). Para cambiar la tabla:

1. Modifica el SQL de `create_table()` (respeta el formato de `dbDelta`: una columna por línea, dos espacios después de `PRIMARY KEY`, `KEY` en lugar de `INDEX`).
2. Sube `SOLU_PLH_DB_VERSION`.

### 8.3 Desinstalación

Desde *Plugins → Borrar*, `uninstall.php` elimina la tabla, las opciones `solu_plh_*` (incluidas la contraseña y la auditoría), la opción de pantalla de los usuarios, el meta temporal `_solu_plh_pending_create` y el cron.

---

## 9. Hooks para desarrolladores

| Hook | Tipo | Uso |
|---|---|---|
| `solu_plh_tracked_fields` | filtro | Agregar o quitar campos registrados `[clave => etiqueta]` |
| `solu_plh_field_labels` | filtro | Cambiar etiquetas o declarar campos nuevos |
| `solu_plh_initial_snapshot_fields` | filtro | Campos de la "foto" al crear o eliminar |
| `solu_plh_before_insert` | filtro | Modificar la fila antes de guardarla; devolver `false` para no guardarla |
| `solu_plh_user_can_view` | filtro | Forzar o denegar el acceso a un usuario |
| `solu_plh_ip_address` | filtro | Obtener la IP real detrás de Cloudflare o un proxy |
| `solu_plh_csv_separator` | filtro | Separador del CSV (`;` por defecto) |

**Ejemplos**

```php
// IP real detrás de Cloudflare.
add_filter( 'solu_plh_ip_address', function ( $ip ) {
    return isset( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_CF_CONNECTING_IP'] ) ) : $ip;
} );

// No registrar los cambios de stock hechos por pedidos.
add_filter( 'solu_plh_before_insert', function ( $row, $changes ) {
    return ( 'order' === $row['source'] ) ? false : $row;
}, 10, 2 );

// Registrar un meta propio (ej. "_garantia").
add_filter( 'solu_plh_field_labels', function ( $labels ) {
    $labels['garantia'] = 'Garantía';
    return $labels;
} );
// + agregar '_garantia' => 'garantia' en Solu_PLH_Tracker::$meta_map.
```

**Uso del repositorio desde otro código**

```php
// Últimos 10 cambios de precio del producto 170.
$logs = Solu_PLH_Repository::query(
    array( 'product_id' => 170, 'field' => 'regular_price' ),
    10, 1
);
```

---

## 10. Depuración

Agrega esto en `wp-config.php`:

```php
define( 'WP_DEBUG', true );
define( 'WP_DEBUG_LOG', true );
define( 'SOLU_PLH_DEBUG', true );
```

Las trazas aparecen en `wp-content/debug.log` con el prefijo `[solu-plh]`. Los errores de base de datos al insertar se registran **siempre**, aunque `SOLU_PLH_DEBUG` esté apagado.

---

## 11. Pruebas manuales recomendadas

| # | Prueba | Resultado esperado |
|---|---|---|
| 1 | Cambiar el título en el editor | `updated` · Nombre con diff |
| 2 | Cambiar precio y stock en el editor | Precio normal y Stock en **una sola fila** |
| 3 | Quitar la imagen destacada | Imagen destacada: miniatura → vacío |
| 4 | Quitar una imagen de la galería y reordenar | Imagen marcada como quitada · "orden cambiado" |
| 5 | Edición rápida del precio | Origen "Edición rápida" |
| 6 | Edición masiva de 3 productos | 3 filas, cada una con **sus propios** cambios |
| 7 | Pedido completado | Stock con origen "Pedido #N (venta)", usuario "Sistema" o el cliente |
| 8 | Cancelar ese pedido | Stock con origen "Pedido #N (devolución de stock)" |
| 9 | Crear un producto (esperar a que se autoguarde y luego publicar) | **Una sola fila** `created` · "Valores iniciales" |
| 10 | Papelera → restaurar → eliminar | `trashed`, `restored`, `deleted` ("Últimos valores") |
| 11 | Editar una variación | Fila con ID de la variación + "padre N", visible en el historial del padre |
| 12 | `PUT /wp-json/wc/v3/products/170` | Origen "API REST" |
| 13 | Guardar sin cambiar nada | No se crea ninguna fila |
| 14 | Buscar por SKU, por ID y por parte del nombre | Encuentra el registro |
| 15 | Exportar CSV con un filtro de campo | Solo filas de ese campo; abre bien en Excel |
| 16 | Usuario sin acceso | No ve el menú ni el metabox |
| 17 | Borrar un mes con la contraseña `cesar` | Se borra solo ese mes y aparece en la auditoría |
| 18 | Borrar un rango eligiendo los meses al revés | Se borra el rango correcto, ambos meses incluidos |
| 19 | Borrar con una contraseña incorrecta | No se borra nada; aparece "Te quedan N intentos" |
| 20 | 5 contraseñas incorrectas seguidas | Bloqueo de 15 minutos, aunque luego se escriba la correcta |
| 21 | Vaciar todo | La tabla queda vacía; la auditoría se conserva |
| 22 | Cambiar la retención sin contraseña | Los demás ajustes se guardan; la retención no cambia |
| 23 | Usuario editor o gestor | No ve "Borrar registros" ni "Ajustes" |

---

## 12. Pendiente / ideas futuras

- **Restaurar un valor anterior** con un clic desde el detalle (usando la API CRUD: `$product->set_<campo>( $before ); $product->save();`).
- Widget de escritorio con los últimos cambios.
- Notificación por correo cuando cambia un precio más de un X %.
- Soporte multisitio (hoy funciona por sitio, con una tabla por sitio).
- Registrar metas de plugins de terceros configurables desde Ajustes.
- Archivo `.pot` de traducción.

---

## 13. Mantenimiento por consola (contraseña, historial y auditoría)

Todos los comandos se ejecutan en la carpeta del sitio. En **Local**, haz clic derecho en el sitio y elige **Open site shell**; ahí ya está disponible WP-CLI.

En los ejemplos SQL, cambia `wp_` si tu prefijo de tablas es otro (está en `$table_prefix`, dentro de `wp-config.php`).

> Desde consola o SQL **no se pide la contraseña interna** ni se anota nada en la auditoría. Quien tiene acceso al servidor o a la base de datos ya tiene control total. Para que quede constancia en la auditoría, usa las pantallas del plugin.

### 13.1 Cambiar la contraseña interna

**Opción recomendada:** *Historial productos → Ajustes → Contraseña interna para borrar*. Pide la actual y dos veces la nueva.

**Con WP-CLI** (se guarda cifrada, igual que desde el panel). Cambia `MiClaveNueva` por la tuya:

```bash
wp eval "update_option( 'solu_plh_delete_pass', wp_hash_password( 'MiClaveNueva' ), false );"
```

**Volver a la contraseña inicial `cesar`:**

```bash
wp option delete solu_plh_delete_pass
```

En el siguiente intento de borrado, el plugin vuelve a crear el hash de `cesar`.

**Por SQL, sin WP-CLI (solo como emergencia):**

```sql
UPDATE wp_options
SET option_value = MD5('MiClaveNueva')
WHERE option_name = 'solu_plh_delete_pass';
```

WordPress todavía acepta hashes MD5 antiguos, pero son débiles. Después de usar esto, cambia la contraseña desde el panel para que quede con el cifrado normal.

**Comprobar qué hay guardado** (debe verse un hash, nunca la contraseña en texto):

```bash
wp option get solu_plh_delete_pass
```

### 13.2 Quitar el bloqueo por intentos fallidos

Después de 5 contraseñas incorrectas, el usuario queda bloqueado 15 minutos. Para quitar el bloqueo antes, primero busca el ID del usuario:

```bash
wp user get perucaos@gmail.com --field=ID
```

Luego borra su contador de intentos (cambia `1` por el ID que te devolvió):

```bash
wp transient delete solu_plh_pw_fail_1
```

Para quitar el bloqueo a **todos** los usuarios:

```sql
DELETE FROM wp_options
WHERE option_name LIKE '\_transient\_solu\_plh\_pw\_fail\_%'
   OR option_name LIKE '\_transient\_timeout\_solu\_plh\_pw\_fail\_%';
```

### 13.3 Vaciar el historial (los logs de productos)

**Opción recomendada:** *Historial productos → Borrar registros*. Permite un mes, un rango de meses o todo, pide la contraseña y queda en la auditoría.

**Ver cuántos registros hay por mes:**

```bash
wp db query "SELECT DATE_FORMAT(created_at, '%Y-%m') AS mes, COUNT(*) AS registros FROM wp_solu_product_log_history GROUP BY mes ORDER BY mes DESC;"
```

**Vaciar todo:**

```bash
wp db query "TRUNCATE TABLE wp_solu_product_log_history;"
```

**Borrar un mes** (ejemplo: marzo de 2026):

```bash
wp db query "DELETE FROM wp_solu_product_log_history WHERE created_at >= '2026-03-01' AND created_at < '2026-04-01';"
```

**Borrar un rango de meses** (ejemplo: de enero a junio de 2026, ambos incluidos). El límite final es el **primer día del mes siguiente** al último mes del rango:

```bash
wp db query "DELETE FROM wp_solu_product_log_history WHERE created_at >= '2026-01-01' AND created_at < '2026-07-01';"
```

**Borrar todo lo anterior a una fecha:**

```bash
wp db query "DELETE FROM wp_solu_product_log_history WHERE created_at < '2026-01-01';"
```

Sin WP-CLI, las mismas sentencias (sin el `wp db query "..."`) funcionan en phpMyAdmin o Adminer.

> Para no tener que vaciar a mano, configura *Ajustes → Retención automática*. Cada día se borran los registros más antiguos que los días indicados.

### 13.4 Auditoría de borrados: dónde se guarda y cómo vaciarla

- **Dónde:** en **una sola fila** de `wp_options`, con `option_name = 'solu_plh_delete_log'`. No usa una tabla propia ni agrega filas nuevas.
- **Tope:** como máximo **30 entradas**. Al llegar la número 31, se descarta la más antigua (`array_slice` en `Solu_PLH_Repository::audit()`, constante `AUDIT_MAX`). Por eso **no crece**.
- **Tamaño:** cada entrada ocupa unos 150 bytes, así que llena son unos 5 KB en total.
- **Rendimiento:** se guarda con `autoload = false`, así que WordPress no la carga en cada página; solo se lee al abrir "Borrar registros".
- **Qué anota:** borrados manuales, intentos con contraseña incorrecta, la retención automática del cron, los cambios de retención y los cambios de contraseña.
- **Para guardar menos entradas:** cambia `const AUDIT_MAX = 30;` en `includes/class-plh-repository.php`.

**Ver la auditoría:**

```bash
wp option get solu_plh_delete_log --format=json
```

**Vaciar la auditoría:**

```bash
wp option delete solu_plh_delete_log
```

```sql
DELETE FROM wp_options WHERE option_name = 'solu_plh_delete_log';
```

### 13.5 Resumen rápido

| Quiero… | Comando |
|---|---|
| Cambiar la contraseña | `wp eval "update_option( 'solu_plh_delete_pass', wp_hash_password( 'MiClaveNueva' ), false );"` |
| Volver a `cesar` | `wp option delete solu_plh_delete_pass` |
| Quitar el bloqueo de un usuario | `wp transient delete solu_plh_pw_fail_<ID>` |
| Ver registros por mes | `wp db query "SELECT DATE_FORMAT(created_at,'%Y-%m') mes, COUNT(*) FROM wp_solu_product_log_history GROUP BY mes;"` |
| Vaciar todo el historial | `wp db query "TRUNCATE TABLE wp_solu_product_log_history;"` |
| Borrar un mes | `wp db query "DELETE FROM wp_solu_product_log_history WHERE created_at >= 'AAAA-MM-01' AND created_at < 'primer día del mes siguiente';"` |
| Ver la auditoría | `wp option get solu_plh_delete_log --format=json` |
| Vaciar la auditoría | `wp option delete solu_plh_delete_log` |
| Restablecer los ajustes | `wp option delete solu_plh_settings` |

---

## 14. Integración con `api_rest_sync` (API externa)

### 14.1 Por qué hace falta

`api_rest_sync` actualiza nombre, precio y stock con **SQL directo (PDO)** sobre `wp_posts`, `wp_postmeta` y `wp_wc_product_meta_lookup`, **sin cargar WordPress**. Por eso los hooks del plugin no se ejecutan y esos cambios no aparecerían en el historial.

La solución es que la API escriba ella misma en `wp_solu_product_log_history`, con el mismo formato que usa el plugin, y **solo si la tabla existe**.

### 14.2 Qué se agregó en la API

| Archivo | Cambio |
|---|---|
| `Libs/ProductHistory.php` | **Nuevo.** Toma la "foto" antes y después, compara, inserta en la tabla y escribe el log de referencia. |
| `Models/ProductModel.php` | 1 línea `use` + en cada función de actualización (`updateProductStockModel`, `updateProductNombreModel`, `updateProductPrecioModel`): 1 línea antes del `try` y un bloque `finally`. |

Patrón aplicado en cada función:

```php
$antes = ProductHistory::snapshot($id_product); // [historial] foto antes del update

try {
    // ... UPDATE existentes, sin cambios ...
} catch (\Exception $e) {
    throw new \Exception($e);
} finally {
    ProductHistory::record($id_product, $cod_prod, $antes); // [historial] compara y guarda
}
```

Se usa `finally` porque esas funciones tienen varios `return` de error. Así se registra lo que **realmente** cambió en la base de datos, aunque el update haya quedado a medias.

### 14.3 Reglas

- **La tabla no existe:** no se registra nada, y se anota **una sola vez por petición** en `Logs/history_AAAA.log`.
- **Nunca rompe la sincronización:** todo está dentro de `try/catch (\Throwable)`; si falla, solo se anota en el log.
- **Solo lo que cambió:** si se envía el mismo valor, no se crea ningún registro. Se normaliza igual que el plugin (`44.00` = `44`, `12.0` = `12`).
- **Campos comparados:** `name` (`post_title`), `sku`, `regular_price`, `sale_price`, `stock_quantity`, `stock_status`. No se compara `_price`, porque es un campo derivado.
- **Prefijo de tablas:** variable `DB_PREFIX` del `.env` (por defecto `wp_`).

### 14.4 Cómo se ve el registro

| Columna | Valor |
|---|---|
| `source` | `api_sync` (en el plugin: "API Sync (api_rest_sync)") |
| `source_ref` | endpoint + código, p. ej. `/api_rest_sync/product/up-product-stock cod:002436` (**sin** el token) |
| `user_id` | `0` (no es un usuario de WordPress) |
| `user_login` | usuario del token JWT (`data_user->user`) o `api_rest_sync` |
| `user_display` | `API: <usuario>` |
| `product_url` | opción `home` + `/?p=<ID>` |
| `created_at` | hora de PHP de la API (`America/Lima`, según `Config/Config.php`) |

### 14.5 Log de referencia (`Logs/history_AAAA.log`)

```
[historial] Registro #1532 | post_id=1595 sku=002436 cod=002436 | /api_rest_sync/product/up-product-stock | stock_quantity: '10' -> '12'
[historial] Tabla wp_solu_product_log_history no existe: no se registra historial en esta petición.
```

El número `#1532` es el `id` de la fila en `wp_solu_product_log_history`, para cruzar el log con el historial del plugin. Se usa `LogInfoSimple`, así que la URL con `?token=` no se escribe en el log.

### 14.6 Costo

Por cada producto actualizado se hacen 4 consultas de lectura extra (la foto antes y después) y, si hubo cambio, 1 `INSERT`. La comprobación de la tabla y la URL del sitio se hacen una sola vez por petición.

### 14.7 Cómo desactivarlo

- Borrar la tabla, o desinstalar el plugin: la API deja de registrar sola.
- O quitar las 3 líneas `finally` del modelo.
