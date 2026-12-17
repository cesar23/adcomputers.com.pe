<?php
/**
 * =============================================================================
 * SOLU PLUGIN CLEANER v2
 * =============================================================================
 * Limpieza de restos de plugins en WordPress, PLUGIN POR PLUGIN:
 *   - Selector de plugins: activos / inactivos / desinstalados / tablas sin identificar
 *   - Tablas del plugin con filas y peso → Vaciar (TRUNCATE), Eliminar (DROP), Optimizar
 *   - Opciones del plugin en wp_options con peso y autoload → Eliminar
 *   - Respaldo SQL automático antes de borrar + restauración con un clic
 *   - Mantenimiento: transients expirados, opciones autoload más pesadas, tablas más pesadas
 *
 * Reglas de seguridad (validadas en el SERVIDOR, no solo en la pantalla):
 *   - Nunca lista ni toca tablas u opciones del core de WordPress (home, siteurl, etc.).
 *   - Si una tabla/opción coincide con un plugin ACTIVO, no se puede eliminar.
 *     Las tablas de logs/caché de plugins activos SÍ se pueden vaciar.
 *   - Librería compartida Action Scheduler: nunca se elimina (solo vaciar su log).
 *   - Las opciones "desconocidas" no se listan: solo se muestra lo que pertenece al plugin elegido.
 *   - Nada viene preseleccionado. Borrar exige escribir una palabra de confirmación.
 *
 * ⚠️ Sube este archivo con un nombre difícil de adivinar y BÓRRALO al terminar.
 * =============================================================================
 */

// ================================ CONFIGURACIÓN ==============================
define('SOLU_BACKUP_MAX_MB', 100);      // Tablas más pesadas no se respaldan automáticamente
define('SOLU_BACKUP_DIR', __DIR__ . '/solu-backups');
define('VERSION_SCRIPT','v1.0.2');


// =============================================================================

ob_start();
error_reporting(E_ALL);
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', __DIR__ . '/solu-cleaner-errors.log');
@set_time_limit(300);

$IS_AJAX = isset($_POST['action']);

function json_exit($data) {
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function solu_self_url() { return strtok($_SERVER['REQUEST_URI'], '?'); }

// ---------------------------------------------------------------------------
// SIN LOGIN: acceso directo. Solo se usa una sesión para el token CSRF,
// que evita que otra web dispare borrados desde tu navegador.
// ---------------------------------------------------------------------------
session_name('solu_cleaner_sess');
session_start();
if (empty($_SESSION['solu_csrf'])) {
    $_SESSION['solu_csrf'] = bin2hex(random_bytes(16));
}
$CSRF = $_SESSION['solu_csrf'];
session_write_close();




// ---------------------------------------------------------------------------
// CONEXIÓN A LA BD (sin cargar WordPress)
// ---------------------------------------------------------------------------
class Simple_WPDB {
    private $mysqli;
    public  $last_error = '';

    public function __construct($host, $user, $pass, $dbname) {
        mysqli_report(MYSQLI_REPORT_OFF);
        $port = null; $socket = null;
        if (strpos($host, ':') !== false) {
            list($h, $extra) = explode(':', $host, 2);
            if (is_numeric($extra)) { $port = (int)$extra; } else { $socket = $extra; }
            $host = $h;
        }
        $this->mysqli = @new mysqli($host, $user, $pass, $dbname, $port, $socket);
        if ($this->mysqli->connect_error) {
            json_exit(['success' => false, 'message' => 'DB Error: ' . $this->mysqli->connect_error]);
        }
        $this->mysqli->set_charset('utf8mb4');
    }
    public function mysqli() { return $this->mysqli; }
    public function query($sql) {
        $r = $this->mysqli->query($sql);
        if ($r === false) { $this->last_error = $this->mysqli->error; return false; }
        if ($r instanceof mysqli_result) $r->free();
        return $this->mysqli->affected_rows;
    }
    public function get_results($sql) {
        $r = $this->mysqli->query($sql);
        if (!$r) { $this->last_error = $this->mysqli->error; return []; }
        $out = [];
        while ($row = $r->fetch_assoc()) $out[] = $row;
        $r->free();
        return $out;
    }
    public function get_var($sql) {
        $r = $this->mysqli->query($sql);
        if (!$r) { $this->last_error = $this->mysqli->error; return null; }
        $row = $r->fetch_array(MYSQLI_NUM);
        $r->free();
        return $row ? $row[0] : null;
    }
    public function escape($v) { return $this->mysqli->real_escape_string((string)$v); }
}

function load_wp_config() {
    $defaults = ['db_host' => '127.0.0.1', 'db_user' => 'root', 'db_pass' => '', 'db_name' => 'wordpress', 'db_prefix' => 'wp_'];
    foreach ([__DIR__ . '/wp-config.php', dirname(__DIR__) . '/wp-config.php'] as $path) {
        if (!is_file($path) || !is_readable($path)) continue;
        $src = file_get_contents($path);
        $ex = function ($key, $def) use ($src) {
            if (preg_match('/define\s*\(\s*[\'"]' . preg_quote($key, '/') . '[\'"]\s*,\s*([\'"])(.*?)\1\s*\)/s', $src, $m)) return $m[2];
            return $def;
        };
        $prefix = $defaults['db_prefix'];
        if (preg_match('/\$table_prefix\s*=\s*[\'"]([^\'"]+)[\'"]/', $src, $m)) $prefix = $m[1];
        $host = $ex('DB_HOST', $defaults['db_host']);
        if ($host === 'localhost') $host = '127.0.0.1';
        return ['db_host' => $host, 'db_user' => $ex('DB_USER', ''), 'db_pass' => $ex('DB_PASSWORD', ''),
                'db_name' => $ex('DB_NAME', ''), 'db_prefix' => $prefix];
    }
    return $defaults;
}

$_db = load_wp_config();
define('DB_HOST',   $_db['db_host']);
define('DB_USER',   $_db['db_user']);
define('DB_PASS',   $_db['db_pass']);
define('DB_NAME',   $_db['db_name']);
define('WP_PREFIX', $_db['db_prefix']);

$wpdb = new Simple_WPDB(DB_HOST, DB_USER, DB_PASS, DB_NAME);
$wpdb->query("SET sql_mode = ''");

// ---------------------------------------------------------------------------
// PROTECCIONES DEL CORE
// ---------------------------------------------------------------------------
function solu_core_tables() {
    return ['commentmeta', 'comments', 'links', 'options', 'postmeta', 'posts', 'term_relationships',
            'term_taxonomy', 'termmeta', 'terms', 'usermeta', 'users', 'blogs', 'blog_versions', 'blogmeta',
            'registration_log', 'signups', 'site', 'sitemeta'];
}

function solu_is_core_option($name) {
    static $exact = null;
    if ($exact === null) {
        $list = [
            'siteurl', 'home', 'blogname', 'blogdescription', 'users_can_register', 'admin_email', 'start_of_week',
            'use_balanceTags', 'use_smilies', 'require_name_email', 'comments_notify', 'posts_per_rss', 'rss_use_excerpt',
            'mailserver_url', 'mailserver_login', 'mailserver_pass', 'mailserver_port', 'default_category',
            'default_comment_status', 'default_ping_status', 'default_pingback_flag', 'posts_per_page', 'date_format',
            'time_format', 'links_updated_date_format', 'comment_moderation', 'moderation_notify', 'permalink_structure',
            'rewrite_rules', 'hack_file', 'blog_charset', 'moderation_keys', 'active_plugins', 'category_base',
            'ping_sites', 'comment_max_links', 'gmt_offset', 'default_email_category', 'recently_edited', 'template',
            'stylesheet', 'comment_registration', 'html_type', 'use_trackback', 'default_role', 'db_version',
            'initial_db_version', 'uploads_use_yearmonth_folders', 'upload_path', 'upload_url_path', 'blog_public',
            'default_link_category', 'show_on_front', 'tag_base', 'show_avatars', 'avatar_rating', 'avatar_default',
            'thumbnail_size_w', 'thumbnail_size_h', 'thumbnail_crop', 'medium_size_w', 'medium_size_h',
            'medium_large_size_w', 'medium_large_size_h', 'large_size_w', 'large_size_h', 'image_default_link_type',
            'image_default_size', 'image_default_align', 'close_comments_for_old_posts', 'close_comments_days_old',
            'thread_comments', 'thread_comments_depth', 'page_comments', 'comments_per_page', 'default_comments_page',
            'comment_order', 'sticky_posts', 'uninstall_plugins', 'timezone_string', 'page_for_posts', 'page_on_front',
            'default_post_format', 'link_manager_enabled', 'finished_splitting_shared_terms', 'site_icon',
            'wp_page_for_privacy_policy', 'show_comments_cookies_opt_in', 'admin_email_lifespan', 'disallowed_keys',
            'blacklist_keys', 'comment_previously_approved', 'auto_plugin_theme_update_emails', 'auto_update_core_dev',
            'auto_update_core_minor', 'auto_update_core_major', 'auto_update_plugins', 'auto_update_themes',
            'wp_force_deactivated_plugins', 'wp_attachment_pages_enabled', 'cron', 'sidebars_widgets', 'WPLANG',
            'fresh_site', 'can_compress_scripts', 'db_upgraded', 'recently_activated', 'current_theme',
            'theme_switched', 'theme_switched_via_customizer', 'customize_stashed_theme_mods', 'auth_key', 'auth_salt',
            'logged_in_key', 'logged_in_salt', 'nonce_key', 'nonce_salt', 'secure_auth_key', 'secure_auth_salt',
            'auto_core_update_notified', 'auto_core_update_failed', 'core_updater.lock', 'auto_updater.lock',
            'dismissed_update_core', 'user_count', 'wp_calendar_block_has_published_posts',
            'finished_updating_comment_type', 'embed_autourls', 'embed_size_w', 'embed_size_h', 'blogcharset',
            'site_logo', 'wp_notes_notify', 'fs_accounts', 'wp_global_styles_' , 'active_sitewide_plugins',
            WP_PREFIX . 'user_roles',
        ];
        $exact = array_fill_keys(array_map('strtolower', $list), true);
    }
    $n = strtolower($name);
    if (isset($exact[$n])) return true;
    foreach (['widget_', 'theme_mods_', 'nav_menu_', 'recovery_', 'https_', 'wp_global_styles'] as $p) {
        if (strpos($n, $p) === 0) return true;
    }
    if (substr($n, -9) === '_children') return true;   // category_children, product_cat_children…
    return false;
}

// Librería compartida por varios plugins (WooCommerce, Rank Math, WP Mail SMTP…): nunca se elimina
function solu_lib_tables()  { return ['actionscheduler_*']; }
function solu_lib_options() { return ['action_scheduler_*', 'actionscheduler_*', 'as_*', 'schema-actionscheduler_*']; }

function solu_transient_base($name) {
    foreach (['_site_transient_timeout_', '_site_transient_', '_transient_timeout_', '_transient_'] as $p) {
        if (strpos($name, $p) === 0) return substr($name, strlen($p));
    }
    return null;
}

function solu_match($name, $globs) {
    static $cache = [];
    foreach ($globs as $g) {
        if (!isset($cache[$g])) $cache[$g] = '/^' . str_replace('\*', '.*', preg_quote($g, '/')) . '$/i';
        if (preg_match($cache[$g], $name)) return true;
    }
    return false;
}

// ---------------------------------------------------------------------------
// MAPA DE PLUGINS CONOCIDOS
//   tables  = tablas que crea (sin prefijo, admite *)
//   logs    = tablas de logs/caché que se pueden VACIAR aunque el plugin esté activo
//   options = nombres de opciones en wp_options (admite *)
// ---------------------------------------------------------------------------
function solu_known_plugins() {
    return [
        'woocommerce' => ['name' => 'WooCommerce',
            'tables' => ['wc_*', 'woocommerce_*', 'actionscheduler_*'],
            'logs' => ['woocommerce_log', 'actionscheduler_logs'],
            'options' => ['woocommerce_*', '_woocommerce_*', 'wc_*', '_wc_*', 'default_product_cat',
                          'current_theme_supports_woocommerce', 'action_scheduler_*', 'actionscheduler_*', 'as_*',
                          'schema-actionscheduler_*']],
        'seo-by-rank-math' => ['name' => 'Rank Math SEO',
            'tables' => ['rank_math_*'],
            'logs' => ['rank_math_404_logs', 'rank_math_redirections_cache', 'rank_math_analytics_*'],
            'options' => ['rank_math*', 'rank-math*', '_rank_math*']],
        'seo-by-rank-math-pro' => ['name' => 'Rank Math SEO PRO', 'tables' => [], 'logs' => [],
            'options' => ['rank_math_pro*', 'rank-math-pro*']],
        'wordpress-seo' => ['name' => 'Yoast SEO',
            'tables' => ['yoast_*'], 'logs' => ['yoast_seo_links'],
            'options' => ['wpseo*', 'yoast_*', 'yoast-*', '_yoast_*']],
        'wordpress-seo-premium' => ['name' => 'Yoast SEO Premium', 'tables' => [], 'logs' => [],
            'options' => ['wpseo_premium*', 'yoast_premium*']],
        'all-in-one-seo-pack' => ['name' => 'All in One SEO',
            'tables' => ['aioseo_*'], 'logs' => ['aioseo_cache', 'aioseo_crawl_cleanup_logs'],
            'options' => ['aioseo*', '_aioseo*']],
        'litespeed-cache' => ['name' => 'LiteSpeed Cache',
            'tables' => ['litespeed_*'],
            'logs' => ['litespeed_avatar', 'litespeed_crawler', 'litespeed_crawler_blacklist', 'litespeed_url', 'litespeed_url_file'],
            'options' => ['litespeed.*', 'litespeed_*', 'litespeed-*', '_litespeed_*']],
        'wordfence' => ['name' => 'Wordfence Security',
            'tables' => ['wf*'],
            'logs' => ['wfhits', 'wflogins', 'wfblockediplog', 'wfstatus', 'wftrafficrates', 'wfsnipcache',
                       'wfreversecache', 'wfcrawlers', 'wflivetraffichuman', 'wffilemods', 'wfknownfilelist',
                       'wfsecurityevents', 'wfwaffailures'],
            'options' => ['wordfence*', 'wf_plugin_*', 'wfls_*']],
        'limit-login-attempts-reloaded' => ['name' => 'Limit Login Attempts Reloaded', 'tables' => ['llar_*'], 'logs' => [],
            'options' => ['limit_login_*', 'llar_*']],
        'code-snippets' => ['name' => 'Code Snippets', 'tables' => ['snippets', 'ms_snippets'], 'logs' => [],
            'options' => ['code_snippets*', 'recently_activated_snippets']],
        'yith-woocommerce-wishlist' => ['name' => 'YITH WooCommerce Wishlist', 'tables' => ['yith_wcwl*'], 'logs' => [],
            'options' => ['yith_wcwl*', 'yith-wcwl-*']],
        'filebird' => ['name' => 'FileBird', 'tables' => ['fbv', 'fbv_*'], 'logs' => [],
            'options' => ['fbv_*', 'njt_fbv*', 'filebird*', '_filebird*', 'njt_filebird*']],
        'filebird-pro' => ['name' => 'FileBird Pro', 'tables' => ['fbv', 'fbv_*'], 'logs' => [],
            'options' => ['fbv_*', 'njt_fbv*', 'filebird*', '_filebird*', 'njt_filebird*']],
        'yaymail' => ['name' => 'YayMail', 'tables' => [], 'logs' => [], 'options' => ['yaymail*', '_yaymail*']],
        'contact-form-7' => ['name' => 'Contact Form 7', 'tables' => [], 'logs' => [], 'options' => ['wpcf7*']],
        'flamingo' => ['name' => 'Flamingo', 'tables' => [], 'logs' => [], 'options' => ['flamingo*']],
        'elementor' => ['name' => 'Elementor', 'tables' => ['e_*'], 'logs' => ['e_events'],
            'options' => ['elementor*', '_elementor*']],
        'elementor-pro' => ['name' => 'Elementor Pro', 'tables' => ['e_*'], 'logs' => ['e_submissions_actions_log', 'e_events'],
            'options' => ['elementor_pro*', '_elementor_pro*']],
        'updraftplus' => ['name' => 'UpdraftPlus', 'tables' => [], 'logs' => [], 'options' => ['updraft*']],
        'wp-mail-smtp' => ['name' => 'WP Mail SMTP', 'tables' => ['wpmailsmtp_*'],
            'logs' => ['wpmailsmtp_debug_events', 'wpmailsmtp_emails_log', 'wpmailsmtp_tasks_meta'],
            'options' => ['wp_mail_smtp*', 'wpmailsmtp*']],
        'easy-wp-smtp' => ['name' => 'Easy WP SMTP', 'tables' => [], 'logs' => [], 'options' => ['swpsmtp_*', 'easy_wp_smtp*']],
        'redirection' => ['name' => 'Redirection', 'tables' => ['redirection_*'],
            'logs' => ['redirection_logs', 'redirection_404'], 'options' => ['redirection_*']],
        'wp-optimize' => ['name' => 'WP-Optimize', 'tables' => ['tm_tasks', 'tm_taskmeta', 'wpo_*'], 'logs' => [],
            'options' => ['wp-optimize*', 'wp_optimize*', 'wpo_*']],
        'akismet' => ['name' => 'Akismet', 'tables' => [], 'logs' => [], 'options' => ['akismet*', 'wordpress_api_key']],
        'jetpack' => ['name' => 'Jetpack', 'tables' => ['jetpack_*'], 'logs' => [], 'options' => ['jetpack*', '_jetpack*']],
        'all-in-one-wp-migration' => ['name' => 'All-in-One WP Migration', 'tables' => [], 'logs' => [], 'options' => ['ai1wm_*']],
        'duplicator' => ['name' => 'Duplicator', 'tables' => ['duplicator_*'], 'logs' => [], 'options' => ['duplicator_*']],
        'wpforms-lite' => ['name' => 'WPForms Lite', 'tables' => ['wpforms_*'], 'logs' => ['wpforms_logs'], 'options' => ['wpforms*']],
        'wpforms' => ['name' => 'WPForms', 'tables' => ['wpforms_*'], 'logs' => ['wpforms_logs'], 'options' => ['wpforms*']],
        'mailpoet' => ['name' => 'MailPoet', 'tables' => ['mailpoet_*'], 'logs' => ['mailpoet_log'], 'options' => ['mailpoet*']],
        'really-simple-ssl' => ['name' => 'Really Simple SSL', 'tables' => ['rsssl_*'], 'logs' => [], 'options' => ['rsssl_*', 'rlrsssl_*']],
        'wp-rocket' => ['name' => 'WP Rocket', 'tables' => ['wpr_*'], 'logs' => [], 'options' => ['wp_rocket_*', 'wp-rocket*', 'rocket_*']],
        'w3-total-cache' => ['name' => 'W3 Total Cache', 'tables' => [], 'logs' => [], 'options' => ['w3tc_*']],
        'wp-super-cache' => ['name' => 'WP Super Cache', 'tables' => [], 'logs' => [], 'options' => ['wpsupercache_*', 'ossdl_*', 'wp_super_cache*']],
        'wp-fastest-cache' => ['name' => 'WP Fastest Cache', 'tables' => [], 'logs' => [], 'options' => ['wpfastestcache*', 'wpfc_*']],
        'sg-cachepress' => ['name' => 'SiteGround Optimizer', 'tables' => [], 'logs' => [], 'options' => ['siteground_optimizer_*']],
        'breeze' => ['name' => 'Breeze', 'tables' => [], 'logs' => [], 'options' => ['breeze_*', 'breeze-*']],
        'autoptimize' => ['name' => 'Autoptimize', 'tables' => [], 'logs' => [], 'options' => ['autoptimize_*']],
        'wp-smushit' => ['name' => 'Smush', 'tables' => ['smush_*'], 'logs' => [], 'options' => ['wp-smush-*', 'wp_smush_*', 'smush_*', 'skip-smush-setup']],
        'ewww-image-optimizer' => ['name' => 'EWWW Image Optimizer', 'tables' => ['ewwwio_*'], 'logs' => [], 'options' => ['ewww_image_optimizer_*', 'ewwwio_*']],
        'google-site-kit' => ['name' => 'Site Kit by Google', 'tables' => [], 'logs' => [], 'options' => ['googlesitekit_*']],
        'insert-headers-and-footers' => ['name' => 'WPCode', 'tables' => ['wpcode_*'], 'logs' => [], 'options' => ['wpcode*', 'ihaf_*']],
        'header-footer-code-manager' => ['name' => 'Header Footer Code Manager', 'tables' => ['hfcm_scripts'], 'logs' => [], 'options' => ['hfcm_*']],
        'js_composer' => ['name' => 'WPBakery Page Builder', 'tables' => [], 'logs' => [], 'options' => ['wpb_js_*']],
        'revslider' => ['name' => 'Slider Revolution', 'tables' => ['revslider_*'], 'logs' => [], 'options' => ['revslider*']],
        'nextend-facebook-connect' => ['name' => 'Nextend Social Login', 'tables' => ['social_users'], 'logs' => [], 'options' => ['nsl_*', 'nextend_*']],
        'popup-maker' => ['name' => 'Popup Maker', 'tables' => ['pum_*'], 'logs' => [], 'options' => ['popmake_*', 'pum_*']],
        'wp-file-manager' => ['name' => 'WP File Manager', 'tables' => ['wpfm_backup'], 'logs' => [], 'options' => ['wp_file_manager*', 'wpfm_*']],
        'loco-translate' => ['name' => 'Loco Translate', 'tables' => [], 'logs' => [], 'options' => ['loco_*']],
        'classic-editor' => ['name' => 'Classic Editor', 'tables' => [], 'logs' => [], 'options' => ['classic-editor-*']],
        'woocommerce-mercadopago' => ['name' => 'Mercado Pago', 'tables' => [], 'logs' => [], 'options' => ['_mp_*', 'mercadopago*']],
        'woocommerce-gateway-stripe' => ['name' => 'WooCommerce Stripe', 'tables' => [], 'logs' => [], 'options' => ['woocommerce_stripe_*', 'wc_stripe_*']],
        'facebook-for-woocommerce' => ['name' => 'Facebook for WooCommerce', 'tables' => [], 'logs' => [], 'options' => ['wc_facebook_*', 'facebook_config']],
        'google-listings-and-ads' => ['name' => 'Google Listings & Ads', 'tables' => ['gla_*'], 'logs' => [], 'options' => ['gla_*']],
        'woocommerce-pdf-invoices-packing-slips' => ['name' => 'PDF Invoices & Packing Slips', 'tables' => ['wcpdf_*'], 'logs' => [], 'options' => ['wpo_wcpdf_*']],
        'complianz-gdpr' => ['name' => 'Complianz', 'tables' => ['cmplz_*'], 'logs' => [], 'options' => ['cmplz_*', 'complianz_*']],
        'cookie-law-info' => ['name' => 'CookieYes', 'tables' => ['cli_*'], 'logs' => [], 'options' => ['cookielawinfo*', 'cli_*', 'wt_cli_*']],
        'wp-statistics' => ['name' => 'WP Statistics', 'tables' => ['statistics_*'],
            'logs' => ['statistics_visit', 'statistics_visitor', 'statistics_visitor_relationships', 'statistics_pages', 'statistics_useronline', 'statistics_exclusions'],
            'options' => ['wp_statistics*']],
        'translatepress-multilingual' => ['name' => 'TranslatePress', 'tables' => ['trp_*'], 'logs' => [], 'options' => ['trp_*']],
        'sitepress-multilingual-cms' => ['name' => 'WPML', 'tables' => ['icl_*'], 'logs' => [], 'options' => ['icl_*', '_icl_*', 'wpml_*']],
        'newsletter' => ['name' => 'Newsletter', 'tables' => ['newsletter*'], 'logs' => [], 'options' => ['newsletter*']],
        'mainwp-child' => ['name' => 'MainWP Child', 'tables' => [], 'logs' => [], 'options' => ['mainwp_child_*']],
        'tablepress' => ['name' => 'TablePress', 'tables' => [], 'logs' => [], 'options' => ['tablepress_*']],
        'advanced-custom-fields' => ['name' => 'ACF', 'tables' => [], 'logs' => [], 'options' => ['acf_*']],
        'advanced-custom-fields-pro' => ['name' => 'ACF PRO', 'tables' => [], 'logs' => [], 'options' => ['acf_*']],
        'duplicate-post' => ['name' => 'Yoast Duplicate Post', 'tables' => [], 'logs' => [], 'options' => ['duplicate_post_*']],
        'disable-comments' => ['name' => 'Disable Comments', 'tables' => [], 'logs' => [], 'options' => ['disable_comments_*']],
        'woo-variation-swatches' => ['name' => 'Variation Swatches', 'tables' => [], 'logs' => [], 'options' => ['woo_variation_swatches*']],
    ];
}

// ---------------------------------------------------------------------------
// PLUGINS INSTALADOS / ACTIVOS
// ---------------------------------------------------------------------------
function solu_plugins_dir() {
    foreach ([__DIR__ . '/wp-content/plugins', dirname(__DIR__) . '/wp-content/plugins'] as $c) {
        if (is_dir($c)) return $c;
    }
    return null;
}

function solu_installed_plugins() {
    $dir = solu_plugins_dir();
    if (!$dir) return [];
    $out = [];
    foreach (scandir($dir) as $item) {
        if ($item === '' || $item[0] === '.') continue;
        $path = $dir . '/' . $item;
        if (!is_dir($path)) continue;
        $files = glob($path . '/*.php') ?: [];
        usort($files, function ($a, $b) use ($item) {
            return (basename($b) === $item . '.php') - (basename($a) === $item . '.php');
        });
        $hdr = '';
        foreach ($files as $f) {
            $c = @file_get_contents($f, false, null, 0, 8192);
            if ($c !== false && preg_match('/^[ \t\/*#@]*Plugin Name:/mi', $c)) { $hdr = $c; break; }
        }
        $get = function ($k) use ($hdr) {
            return ($hdr !== '' && preg_match('/^[ \t\/*#@]*' . preg_quote($k, '/') . ':\s*(.+)$/mi', $hdr, $m))
                ? trim(strip_tags($m[1])) : '';
        };
        $out[$item] = ['slug' => $item, 'name' => $get('Plugin Name') ?: $item,
                       'version' => $get('Version'), 'textdomain' => $get('Text Domain')];
    }
    return $out;
}

function solu_active_slugs() {
    global $wpdb;
    $raw = $wpdb->get_var("SELECT option_value FROM `" . WP_PREFIX . "options` WHERE option_name = 'active_plugins'");
    $list = $raw ? @unserialize($raw) : [];
    if (!is_array($list)) return [];
    $slugs = [];
    foreach ($list as $p) $slugs[] = explode('/', $p)[0];
    return $slugs;
}

function solu_heuristic_patterns($slug, $textdomain = '') {
    $tokens = [];
    foreach ([$slug, $textdomain] as $s) {
        $s = strtolower(trim((string)$s));
        if ($s === '') continue;
        $tokens[] = str_replace('-', '_', $s);
        $tokens[] = str_replace('-', '', $s);
        $tokens[] = $s;
    }
    $tokens = array_unique(array_filter($tokens, function ($t) { return strlen($t) >= 4; }));
    $t = []; $o = [];
    foreach ($tokens as $k) {
        $t[] = $k; $t[] = $k . '_*';
        $o[] = $k; $o[] = $k . '_*'; $o[] = $k . '-*'; $o[] = $k . '.*';
    }
    return ['tables' => array_values(array_unique($t)), 'options' => array_values(array_unique($o)), 'logs' => []];
}

function solu_extra_patterns($extra) {
    $extra = strtolower(preg_replace('/[^a-zA-Z0-9_\-\.]/', '', (string)$extra));
    $p = strtolower(WP_PREFIX);
    if ($extra !== '' && strpos($extra, $p) === 0) $extra = substr($extra, strlen($p));
    if (strlen($extra) < 3) return null;
    return ['tables' => [$extra . '*'], 'options' => [$extra . '*'], 'logs' => []];
}

// ---------------------------------------------------------------------------
// CONTEXTO: tablas, opciones y candidatos (plugins) con sus patrones
// ---------------------------------------------------------------------------
function solu_ctx() {
    global $wpdb;
    static $ctx = null;
    if ($ctx !== null) return $ctx;

    $prefix    = WP_PREFIX;
    $installed = solu_installed_plugins();
    $active    = solu_active_slugs();
    $known     = solu_known_plugins();
    $core_tbl  = solu_core_tables();

    // Tablas con el prefijo de este WordPress (excluye core y subsitios multisite)
    $tables = [];
    $rows = $wpdb->get_results("SELECT TABLE_NAME AS n, TABLE_ROWS AS r, (DATA_LENGTH + INDEX_LENGTH) AS b,
                                       DATA_FREE AS f, ENGINE AS e
                                FROM information_schema.TABLES
                                WHERE TABLE_SCHEMA = '" . $wpdb->escape(DB_NAME) . "'");
    foreach ($rows as $r) {
        if (strpos($r['n'], $prefix) !== 0) continue;
        $short = substr($r['n'], strlen($prefix));
        if (in_array(strtolower($short), $core_tbl, true)) continue;
        if (preg_match('/^\d+_/', $short)) continue;
        $tables[$r['n']] = ['name' => $r['n'], 'short' => $short, 'rows' => (int)$r['r'],
                            'bytes' => (int)$r['b'], 'free' => (int)$r['f'], 'engine' => (string)$r['e']];
    }

    // Opciones (sin las del core)
    $options = [];
    $ot = $prefix . 'options';
    foreach ($wpdb->get_results("SELECT option_name AS n, LENGTH(option_value) AS b, autoload AS a,
                                        LEFT(option_value, 160) AS v FROM `{$ot}`") as $r) {
        if (solu_is_core_option($r['n'])) continue;
        $base = solu_transient_base($r['n']);
        if ($base !== null && solu_is_core_option($base)) continue;
        $options[$r['n']] = ['name' => $r['n'], 'bytes' => (int)$r['b'], 'autoload' => (string)$r['a'],
                             'preview' => (string)$r['v'], 'transient' => $base !== null,
                             'target' => $base !== null ? $base : $r['n']];
    }

    // Candidatos
    $norm = function ($p) {
        return ['tables' => isset($p['tables']) ? $p['tables'] : [], 'logs' => isset($p['logs']) ? $p['logs'] : [],
                'options' => isset($p['options']) ? $p['options'] : []];
    };
    $cands = [];
    foreach ($installed as $slug => $info) {
        $isKnown = isset($known[$slug]);
        $cands[$slug] = ['slug' => $slug, 'name' => $info['name'], 'version' => $info['version'],
            'status' => in_array($slug, $active, true) ? 'active' : 'inactive', 'fuzzy' => !$isKnown,
            'pat' => $norm($isKnown ? $known[$slug] : solu_heuristic_patterns($slug, $info['textdomain']))];
    }
    foreach ($known as $slug => $k) {
        if (isset($cands[$slug])) continue;
        $cands[$slug] = ['slug' => $slug, 'name' => $k['name'], 'version' => '', 'status' => 'uninstalled',
                         'fuzzy' => false, 'pat' => $norm($k)];
    }

    // Tablas que no pertenecen a ningún plugin → grupos "sin identificar" (lista exacta de tablas)
    $groups = [];
    foreach ($tables as $t) {
        $owned = false;
        foreach ($cands as $c) { if (solu_match($t['short'], $c['pat']['tables'])) { $owned = true; break; } }
        if ($owned) continue;
        $tok = strtolower(explode('_', $t['short'])[0]);
        if ($tok === '') $tok = strtolower($t['short']);
        $groups[$tok][] = $t['short'];
    }
    foreach ($groups as $tok => $list) {
        $cands['unknown__' . $tok] = ['slug' => 'unknown__' . $tok, 'name' => 'Sin identificar: ' . $prefix . $tok . '…',
            'version' => '', 'status' => 'unknown', 'fuzzy' => true,
            'pat' => ['tables' => $list, 'logs' => [], 'options' => []]];
    }

    $activePats = [];
    foreach ($cands as $s => $c) if ($c['status'] === 'active') $activePats[$s] = $c['pat'];

    $ctx = compact('tables', 'options', 'cands', 'activePats');
    return $ctx;
}

function solu_active_owner($name, $kind) {
    $ctx = solu_ctx();
    foreach ($ctx['activePats'] as $s => $p) if (solu_match($name, $p[$kind])) return $s;
    return null;
}

function solu_guess_owner($name, $kind) {
    $ctx = solu_ctx();
    $ao = solu_active_owner($name, $kind);
    if ($ao) return $ctx['cands'][$ao]['name'];
    foreach ($ctx['cands'] as $c) if (solu_match($name, $c['pat'][$kind])) return $c['name'];
    return '';
}

/** Devuelve todo lo que pertenece a un plugin, con permisos calculados en el servidor. */
function solu_scan($slug, $extra = '') {
    $ctx = solu_ctx();
    if (!isset($ctx['cands'][$slug])) return null;
    $c = $ctx['cands'][$slug];
    $pat = $c['pat'];
    $fuzzy = $c['fuzzy'];
    $ex = solu_extra_patterns($extra);
    if ($ex) {
        $pat['tables']  = array_merge($pat['tables'], $ex['tables']);
        $pat['options'] = array_merge($pat['options'], $ex['options']);
        $fuzzy = true;
    }

    $tables = [];
    foreach ($ctx['tables'] as $t) {
        if (!solu_match($t['short'], $pat['tables'])) continue;
        $ao    = solu_active_owner($t['short'], 'tables');
        $isLog = solu_match($t['short'], $pat['logs']) || ($ao && solu_match($t['short'], $ctx['cands'][$ao]['pat']['logs']));
        $isLib = solu_match($t['short'], solu_lib_tables());
        $canDrop  = !$ao && !$isLib;
        $canTrunc = $canDrop || $isLog;
        $note = $isLib ? 'Librería compartida (Action Scheduler): no se elimina'
              : ($ao ? 'En uso por plugin activo: ' . $ctx['cands'][$ao]['name'] : '');
        $tables[] = $t + ['is_log' => (bool)$isLog, 'is_lib' => $isLib, 'can_drop' => $canDrop,
                          'can_truncate' => $canTrunc, 'note' => $note];
    }
    usort($tables, function ($a, $b) { return $b['bytes'] - $a['bytes']; });

    $options = [];
    foreach ($ctx['options'] as $o) {
        if (!solu_match($o['target'], $pat['options'])) continue;
        $ao    = $o['transient'] ? null : solu_active_owner($o['target'], 'options');
        $isLib = !$o['transient'] && solu_match($o['target'], solu_lib_options());
        $can   = $o['transient'] || (!$ao && !$isLib);
        $note  = $o['transient'] ? 'Transient (caché temporal)'
               : ($isLib ? 'Librería compartida (Action Scheduler)'
               : ($ao ? 'En uso por plugin activo: ' . $ctx['cands'][$ao]['name'] : ''));
        $options[] = $o + ['can_delete' => $can, 'note' => $note];
    }
    usort($options, function ($a, $b) { return $b['bytes'] - $a['bytes']; });

    return ['plugin' => ['slug' => $c['slug'], 'name' => $c['name'], 'version' => $c['version'],
                         'status' => $c['status'], 'fuzzy' => $fuzzy],
            'tables' => $tables, 'options' => $options];
}

// ---------------------------------------------------------------------------
// RESPALDOS
// ---------------------------------------------------------------------------
function solu_backup_dir() {
    if (!is_dir(SOLU_BACKUP_DIR)) {
        @mkdir(SOLU_BACKUP_DIR, 0750, true);
    }
    if (!is_file(SOLU_BACKUP_DIR . '/.htaccess')) {
        @file_put_contents(SOLU_BACKUP_DIR . '/.htaccess', "Require all denied\nDeny from all\n");
        @file_put_contents(SOLU_BACKUP_DIR . '/index.php', "<?php http_response_code(403);");
    }
    return SOLU_BACKUP_DIR;
}

function solu_backup_open($label) {
    $dir = solu_backup_dir();
    $label = substr(preg_replace('/[^a-zA-Z0-9_\-]/', '', $label), 0, 60);
    $file = $dir . '/' . date('Ymd-His') . '-' . $label . '-' . bin2hex(random_bytes(3)) . '.sql';
    $h = @fopen($file, 'w');
    if (!$h) return [null, null];
    fwrite($h, '-- Solu Plugin Cleaner backup ' . date('c') . ' | BD: ' . DB_NAME . "\n");
    return [$file, $h];
}

function solu_dump_rows($h, $table, $where = '') {
    global $wpdb;
    $m = $wpdb->mysqli();
    $res = $m->query("SELECT * FROM `{$table}` {$where}", MYSQLI_USE_RESULT);
    if (!$res) return 'Error leyendo datos: ' . $m->error;
    $batch = []; $cols = null; $bytes = 0;
    while ($r = $res->fetch_assoc()) {
        if ($cols === null) $cols = '(`' . implode('`,`', array_keys($r)) . '`)';
        $vals = [];
        foreach ($r as $v) $vals[] = $v === null ? 'NULL' : "'" . $m->real_escape_string($v) . "'";
        $line = '(' . implode(',', $vals) . ')';
        $batch[] = $line; $bytes += strlen($line);
        if (count($batch) >= 200 || $bytes > 1048576) {
            fwrite($h, "INSERT IGNORE INTO `{$table}` {$cols} VALUES " . implode(',', $batch) . ";\n");
            $batch = []; $bytes = 0;
        }
    }
    if ($batch) fwrite($h, "INSERT IGNORE INTO `{$table}` {$cols} VALUES " . implode(',', $batch) . ";\n");
    $res->free();
    return true;
}

function solu_dump_table($h, $table) {
    global $wpdb;
    $m = $wpdb->mysqli();
    $r = $m->query("SHOW CREATE TABLE `{$table}`");
    if (!$r) return 'No se pudo leer la estructura: ' . $m->error;
    $row = $r->fetch_row();
    $r->free();
    $create = preg_replace('/^CREATE TABLE/i', 'CREATE TABLE IF NOT EXISTS', $row[1]);
    $create = preg_replace('/\s*[\r\n]+\s*/', ' ', $create);
    fwrite($h, "-- Tabla: {$table}\n{$create};\n");
    return solu_dump_rows($h, $table);
}

function solu_valid_backup_name($name) {
    $name = basename((string)$name);
    if (!preg_match('/^[A-Za-z0-9_\-\.]+\.sql$/', $name)) return null;
    $path = solu_backup_dir() . '/' . $name;
    return is_file($path) ? $path : null;
}

// Descarga de respaldo (GET con token)
if (isset($_GET['download'])) {
    if (!hash_equals($CSRF, (string)($_GET['csrf'] ?? ''))) { http_response_code(403); exit('Token inválido'); }
    $path = solu_valid_backup_name($_GET['download']);
    if (!$path) { http_response_code(404); exit('No existe'); }
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: application/sql');
    header('Content-Disposition: attachment; filename="' . basename($path) . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

// ---------------------------------------------------------------------------
// HANDLERS AJAX
// ---------------------------------------------------------------------------
if ($IS_AJAX) {
    if (!hash_equals($CSRF, (string)($_POST['csrf'] ?? ''))) {
        json_exit(['success' => false, 'message' => 'Token de seguridad inválido o sesión expirada. Recarga la página (F5).']);
    }
    $action = (string)$_POST['action'];
    $slug   = isset($_POST['slug']) ? (string)$_POST['slug'] : '';
    $extra  = isset($_POST['extra']) ? (string)$_POST['extra'] : '';
    $ot     = WP_PREFIX . 'options';

    // --- Resumen de todos los plugins ---
    if ($action === 'overview') {
        $ctx = solu_ctx();
        $list = [];
        foreach ($ctx['cands'] as $s => $c) {
            $d = solu_scan($s);
            $tb = 0; foreach ($d['tables'] as $t) $tb += $t['bytes'];
            $ob = 0; foreach ($d['options'] as $o) $ob += $o['bytes'];
            $nt = count($d['tables']); $no = count($d['options']);
            if (($c['status'] === 'uninstalled' || $c['status'] === 'unknown') && $nt + $no === 0) continue;
            $list[] = ['slug' => $s, 'name' => $c['name'], 'version' => $c['version'], 'status' => $c['status'],
                       'fuzzy' => $c['fuzzy'], 'tables' => $nt, 'tables_bytes' => $tb,
                       'options' => $no, 'options_bytes' => $ob];
        }
        usort($list, function ($a, $b) {
            return ($b['tables_bytes'] + $b['options_bytes']) - ($a['tables_bytes'] + $a['options_bytes']);
        });
        json_exit(['success' => true, 'plugins' => $list]);
    }

    // --- Detalle de un plugin ---
    if ($action === 'plugin_detail') {
        $d = solu_scan($slug, $extra);
        if (!$d) json_exit(['success' => false, 'message' => 'Plugin no encontrado.']);
        json_exit(['success' => true] + $d);
    }

    // --- Acción sobre UNA tabla: truncate | drop | optimize ---
    if ($action === 'table_action') {
        $op = (string)($_POST['op'] ?? '');
        $name = (string)($_POST['table'] ?? '');
        $backup = ($_POST['backup'] ?? '1') === '1';
        if (!in_array($op, ['truncate', 'drop', 'optimize'], true)) json_exit(['success' => false, 'message' => 'Operación inválida.']);

        $d = solu_scan($slug, $extra);
        if (!$d) json_exit(['success' => false, 'message' => 'Plugin no encontrado.']);
        $t = null;
        foreach ($d['tables'] as $x) if ($x['name'] === $name) { $t = $x; break; }
        if (!$t) json_exit(['success' => false, 'message' => 'La tabla no pertenece a este plugin o no existe.']);
        if ($op === 'drop' && !$t['can_drop'])         json_exit(['success' => false, 'message' => 'Protegida: ' . ($t['note'] ?: 'no se puede eliminar')]);
        if ($op === 'truncate' && !$t['can_truncate']) json_exit(['success' => false, 'message' => 'Protegida: ' . ($t['note'] ?: 'no se puede vaciar')]);

        $bfile = '';
        if ($op !== 'optimize' && $backup) {
            if ($t['bytes'] > SOLU_BACKUP_MAX_MB * 1048576) {
                json_exit(['success' => false, 'message' => 'Pesa ' . round($t['bytes'] / 1048576, 1) . ' MB: demasiado para respaldo automático. Desmarca el respaldo solo si ya tienes un backup externo.']);
            }
            list($file, $h) = solu_backup_open($slug . '-' . $op . '-' . $t['short']);
            if (!$h) json_exit(['success' => false, 'message' => 'No se pudo crear el archivo de respaldo (permisos de carpeta).']);
            $ok = solu_dump_table($h, $name);
            fclose($h);
            if ($ok !== true) { @unlink($file); json_exit(['success' => false, 'message' => 'Respaldo falló: ' . $ok]); }
            $bfile = basename($file);
        }

        $sql = $op === 'truncate' ? "TRUNCATE TABLE `{$name}`" : ($op === 'drop' ? "DROP TABLE `{$name}`" : "OPTIMIZE TABLE `{$name}`");
        if ($wpdb->query($sql) === false) json_exit(['success' => false, 'message' => 'Error MySQL: ' . $wpdb->last_error, 'backup' => $bfile]);
        $msg = ['truncate' => 'Vaciada', 'drop' => 'Eliminada', 'optimize' => 'Optimizada'][$op];
        json_exit(['success' => true, 'message' => $msg . ' (' . round($t['bytes'] / 1048576, 2) . ' MB)', 'backup' => $bfile]);
    }

    // --- Eliminar opciones de un plugin ---
    if ($action === 'delete_options') {
        $names = isset($_POST['names']) && is_array($_POST['names']) ? array_map('strval', $_POST['names']) : [];
        $backup = ($_POST['backup'] ?? '1') === '1';
        if (!$names) json_exit(['success' => false, 'message' => 'No se enviaron opciones.']);
        $d = solu_scan($slug, $extra);
        if (!$d) json_exit(['success' => false, 'message' => 'Plugin no encontrado.']);
        $map = [];
        foreach ($d['options'] as $o) $map[$o['name']] = $o;

        $allowed = []; $skipped = []; $bytes = 0;
        foreach (array_unique($names) as $n) {
            if (!isset($map[$n]))            { $skipped[] = ['name' => $n, 'reason' => 'No pertenece a este plugin']; continue; }
            if (!$map[$n]['can_delete'])     { $skipped[] = ['name' => $n, 'reason' => $map[$n]['note'] ?: 'Protegida']; continue; }
            if (solu_is_core_option($n))     { $skipped[] = ['name' => $n, 'reason' => 'Core de WordPress']; continue; }
            $allowed[] = $n; $bytes += $map[$n]['bytes'];
        }
        if (!$allowed) json_exit(['success' => false, 'message' => 'Ninguna opción seleccionada se puede eliminar.', 'skipped' => $skipped]);

        $bfile = '';
        $in = implode(',', array_map(function ($n) use ($wpdb) { return "'" . $wpdb->escape($n) . "'"; }, $allowed));
        if ($backup) {
            list($file, $h) = solu_backup_open($slug . '-options');
            if (!$h) json_exit(['success' => false, 'message' => 'No se pudo crear el archivo de respaldo (permisos de carpeta).']);
            $ok = solu_dump_rows($h, $ot, "WHERE option_name IN ({$in})");
            fclose($h);
            if ($ok !== true) { @unlink($file); json_exit(['success' => false, 'message' => 'Respaldo falló: ' . $ok]); }
            $bfile = basename($file);
        }
        $deleted = 0;
        foreach (array_chunk($allowed, 100) as $chunk) {
            $inc = implode(',', array_map(function ($n) use ($wpdb) { return "'" . $wpdb->escape($n) . "'"; }, $chunk));
            $r = $wpdb->query("DELETE FROM `{$ot}` WHERE option_name IN ({$inc})");
            if ($r === false) json_exit(['success' => false, 'message' => 'Error MySQL: ' . $wpdb->last_error, 'backup' => $bfile]);
            $deleted += $r;
        }
        json_exit(['success' => true, 'deleted' => $deleted, 'bytes' => $bytes, 'skipped' => $skipped, 'backup' => $bfile]);
    }

    // --- Mantenimiento: información ---
    if ($action === 'maint_info') {
        $now = time();
        $expired = (int)$wpdb->get_var("SELECT COUNT(*) FROM `{$ot}`
            WHERE (option_name LIKE '\\_transient\\_timeout\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%')
            AND CAST(option_value AS UNSIGNED) < {$now}");
        $tr = $wpdb->get_results("SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(option_value)),0) AS b FROM `{$ot}`
            WHERE option_name LIKE '\\_transient\\_%' OR option_name LIKE '\\_site\\_transient\\_%'");
        $al = $wpdb->get_results("SELECT COUNT(*) AS c, COALESCE(SUM(LENGTH(option_value)),0) AS b FROM `{$ot}`
            WHERE autoload IN ('yes','on','auto-on','auto')");
        $top = $wpdb->get_results("SELECT option_name AS n, LENGTH(option_value) AS b, autoload AS a FROM `{$ot}`
            WHERE autoload IN ('yes','on','auto-on','auto') ORDER BY LENGTH(option_value) DESC LIMIT 25");
        foreach ($top as &$t) {
            $base = solu_transient_base($t['n']);
            $t['core']  = solu_is_core_option($t['n']);
            $t['owner'] = $t['core'] ? 'WordPress core' : solu_guess_owner($base !== null ? $base : $t['n'], 'options');
            $t['b'] = (int)$t['b'];
        }
        unset($t);
        $tbls = $wpdb->get_results("SELECT TABLE_NAME AS n, TABLE_ROWS AS r, (DATA_LENGTH + INDEX_LENGTH) AS b, DATA_FREE AS f
            FROM information_schema.TABLES WHERE TABLE_SCHEMA = '" . $wpdb->escape(DB_NAME) . "'
            AND TABLE_NAME LIKE '" . $wpdb->escape(str_replace('_', '\\_', WP_PREFIX)) . "%'
            ORDER BY (DATA_LENGTH + INDEX_LENGTH) DESC LIMIT 20");
        $core_tbl = solu_core_tables();
        foreach ($tbls as &$t) {
            $short = substr($t['n'], strlen(WP_PREFIX));
            $t['owner'] = in_array(strtolower($short), $core_tbl, true) ? 'WordPress core' : solu_guess_owner($short, 'tables');
            $t['b'] = (int)$t['b']; $t['r'] = (int)$t['r']; $t['f'] = (int)$t['f'];
        }
        unset($t);
        json_exit(['success' => true, 'expired' => $expired,
                   'transients' => ['count' => (int)$tr[0]['c'], 'bytes' => (int)$tr[0]['b']],
                   'autoload' => ['count' => (int)$al[0]['c'], 'bytes' => (int)$al[0]['b']],
                   'top_autoload' => $top, 'top_tables' => $tbls]);
    }

    // --- Mantenimiento: borrar transients EXPIRADOS (lo mismo que hace WordPress) ---
    if ($action === 'maint_clean_expired') {
        $now = time();
        $total = 0;
        $q = [
            "DELETE a, b FROM `{$ot}` a INNER JOIN `{$ot}` b
               ON b.option_name = CONCAT('_transient_timeout_', SUBSTRING(a.option_name, 12))
             WHERE a.option_name LIKE '\\_transient\\_%' AND a.option_name NOT LIKE '\\_transient\\_timeout\\_%'
               AND CAST(b.option_value AS UNSIGNED) < {$now}",
            "DELETE a, b FROM `{$ot}` a INNER JOIN `{$ot}` b
               ON b.option_name = CONCAT('_site_transient_timeout_', SUBSTRING(a.option_name, 17))
             WHERE a.option_name LIKE '\\_site\\_transient\\_%' AND a.option_name NOT LIKE '\\_site\\_transient\\_timeout\\_%'
               AND CAST(b.option_value AS UNSIGNED) < {$now}",
            "DELETE FROM `{$ot}` WHERE (option_name LIKE '\\_transient\\_timeout\\_%' OR option_name LIKE '\\_site\\_transient\\_timeout\\_%')
               AND CAST(option_value AS UNSIGNED) < {$now}",
        ];
        foreach ($q as $sql) {
            $r = $wpdb->query($sql);
            if ($r === false) json_exit(['success' => false, 'message' => 'Error MySQL: ' . $wpdb->last_error]);
            $total += $r;
        }
        json_exit(['success' => true, 'message' => $total . ' filas de transients expirados eliminadas.']);
    }

    // --- Respaldos ---
    if ($action === 'backups_list') {
        $out = [];
        foreach (glob(solu_backup_dir() . '/*.sql') ?: [] as $f) {
            $out[] = ['name' => basename($f), 'size' => filesize($f), 'time' => date('Y-m-d H:i:s', filemtime($f))];
        }
        usort($out, function ($a, $b) { return strcmp($b['name'], $a['name']); });
        json_exit(['success' => true, 'backups' => $out, 'dir' => SOLU_BACKUP_DIR]);
    }

    if ($action === 'backup_restore') {
        $path = solu_valid_backup_name($_POST['name'] ?? '');
        if (!$path) json_exit(['success' => false, 'message' => 'Respaldo no encontrado.']);
        $m = $wpdb->mysqli();
        $m->query('SET FOREIGN_KEY_CHECKS = 0');
        $h = fopen($path, 'r');
        $ok = 0; $err = 0; $errs = [];
        while (($line = fgets($h)) !== false) {
            $line = rtrim($line, "\r\n");
            if ($line === '' || strpos($line, '--') === 0) continue;
            if ($m->query($line)) { $ok++; } else { $err++; if (count($errs) < 5) $errs[] = $m->error; }
        }
        fclose($h);
        $m->query('SET FOREIGN_KEY_CHECKS = 1');
        json_exit(['success' => $err === 0, 'message' => "Restauración: {$ok} sentencias OK, {$err} errores." . ($errs ? ' ' . implode(' | ', $errs) : '')]);
    }

    if ($action === 'backup_delete') {
        $path = solu_valid_backup_name($_POST['name'] ?? '');
        if (!$path) json_exit(['success' => false, 'message' => 'Respaldo no encontrado.']);
        @unlink($path);
        json_exit(['success' => true]);
    }

    json_exit(['success' => false, 'message' => 'Acción desconocida.']);
}

// ---------------------------------------------------------------------------
// HTML
// ---------------------------------------------------------------------------
?><!DOCTYPE html>
<html lang="es">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Solu Plugin Cleaner</title>
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
<style>
*,*::before,*::after{box-sizing:border-box;margin:0;padding:0}
:root{--bg0:#0d0d0d;--bg1:#141414;--bg2:#1c1c1c;--bg3:#242424;--bg4:#2e2e2e;--border:#333;--text:#d4d4d4;--muted:#7b8494;
--blue:#3b82f6;--green:#22c55e;--yellow:#f59e0b;--red:#ef4444;--purple:#a855f7;--cyan:#06b6d4;--radius:8px}
html,body{background:var(--bg0);color:var(--text);font-family:'Segoe UI',system-ui,sans-serif;font-size:14px;line-height:1.55}
a{color:var(--blue);text-decoration:none}
code{font-family:Consolas,Menlo,monospace}
.app{max-width:1200px;margin:0 auto;padding:24px 16px 60px}
.app-header{display:flex;align-items:center;gap:14px;margin-bottom:24px;padding-bottom:18px;border-bottom:1px solid var(--border);flex-wrap:wrap}
.logo{width:42px;height:42px;background:var(--blue);border-radius:10px;display:grid;place-items:center;color:#fff;font-size:19px}
.app-header h1{font-size:19px;color:#fff}.app-header p{font-size:12px;color:var(--muted)}
.hdr-right{margin-left:auto;display:flex;gap:8px;align-items:center;flex-wrap:wrap}
.badge-db{background:var(--bg3);border:1px solid var(--border);border-radius:6px;padding:6px 12px;font-size:11px;color:var(--muted)}
.badge-db span{color:var(--cyan);font-weight:600}
.tabs{display:flex;border:1px solid var(--border);border-radius:var(--radius);overflow:hidden;margin-bottom:20px}
.tab{flex:1;background:var(--bg2);border:0;border-right:1px solid var(--border);color:var(--muted);padding:13px 8px;font-weight:600;font-size:13px;cursor:pointer}
.tab:last-child{border-right:0}.tab.active{background:var(--bg3);color:#fff;box-shadow:inset 0 -2px 0 var(--blue)}
.panel{display:none}.panel.active{display:block}
.card{background:var(--bg1);border:1px solid var(--border);border-radius:var(--radius);padding:18px;margin-bottom:16px}
.card-title{font-size:14px;font-weight:700;color:#fff;margin-bottom:4px}.card-sub{font-size:12px;color:var(--muted);margin-bottom:14px}
.btn{display:inline-flex;align-items:center;gap:7px;padding:8px 15px;border-radius:6px;font-size:13px;font-weight:600;border:0;cursor:pointer}
.btn:disabled{opacity:.4;cursor:not-allowed}.btn:hover:not(:disabled){opacity:.85}
.btn-primary{background:var(--blue);color:#fff}.btn-danger{background:var(--red);color:#fff}.btn-warning{background:var(--yellow);color:#000}
.btn-ghost{background:var(--bg3);color:var(--text);border:1px solid var(--border)}.btn-sm{padding:5px 11px;font-size:12px}
.tbl-wrap{overflow-x:auto}
table{width:100%;border-collapse:collapse;font-size:13px}
th{background:var(--bg3);color:var(--muted);font-weight:600;text-align:left;padding:9px 10px;white-space:nowrap;border-bottom:1px solid var(--border)}
td{padding:8px 10px;border-bottom:1px solid var(--bg3);vertical-align:middle}
tr:hover td{background:var(--bg2)}tr.dim td{opacity:.5}
.r{text-align:right}.nowrap{white-space:nowrap}.muted{color:var(--muted)}
.chk{width:16px;height:16px;cursor:pointer;accent-color:var(--blue)}.chk:disabled{cursor:not-allowed}
.tag{display:inline-block;padding:2px 8px;border-radius:4px;font-size:11px;font-weight:600;white-space:nowrap}
.tag-active{background:rgba(34,197,94,.15);color:var(--green)}.tag-inactive{background:rgba(245,158,11,.15);color:var(--yellow)}
.tag-uninstalled{background:rgba(239,68,68,.15);color:var(--red)}.tag-unknown{background:rgba(123,132,148,.18);color:#aab}
.tag-log{background:rgba(6,182,212,.15);color:var(--cyan)}.tag-lib{background:rgba(168,85,247,.15);color:var(--purple)}
.alert{padding:10px 14px;border-radius:6px;font-size:13px;margin-bottom:12px;display:flex;gap:10px;align-items:flex-start}
.alert-info{background:rgba(59,130,246,.1);border-left:3px solid var(--blue)}
.alert-warn{background:rgba(245,158,11,.1);border-left:3px solid var(--yellow);color:var(--yellow)}
.alert-err{background:rgba(239,68,68,.1);border-left:3px solid var(--red);color:#fca5a5}
.bar{display:flex;gap:8px;flex-wrap:wrap;align-items:center;margin-bottom:12px}
.bar input[type=text],.bar select{background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:var(--text);padding:7px 10px;font-size:13px}
.bar input[type=text]{flex:1;min-width:160px}.bar select:focus,.bar input:focus{outline:none;border-color:var(--blue)}
#plugin-select{flex:2;min-width:260px;font-size:14px;padding:9px 10px}
.chips{display:flex;gap:10px;flex-wrap:wrap;margin-bottom:14px}
.chip{background:var(--bg2);border:1px solid var(--border);border-radius:6px;padding:8px 14px;cursor:pointer;min-width:110px}
.chip .v{font-size:20px;font-weight:700;color:#fff;line-height:1.1}.chip .l{font-size:11px;color:var(--muted)}
.chip.on{border-color:var(--blue);background:var(--bg3)}
.sel-bar{display:flex;gap:10px;flex-wrap:wrap;align-items:center;padding:9px 12px;background:var(--bg3);border-radius:6px;margin:10px 0}
.sel-bar label{display:flex;gap:7px;align-items:center;font-weight:600;cursor:pointer}
.sel-info{margin-left:auto;color:var(--muted);font-size:12px}
.section-h{display:flex;align-items:center;gap:10px;margin:18px 0 4px;flex-wrap:wrap}
.section-h h3{font-size:14px;color:#fff}
.log{background:var(--bg2);border:1px solid var(--border);border-radius:6px;padding:10px;max-height:280px;overflow-y:auto;font-size:12px;margin-top:10px}
.log:empty{display:none}
.log-item{display:flex;gap:8px;padding:4px 0;border-bottom:1px solid var(--bg3)}.log-item:last-child{border-bottom:0}
.log-item .m{margin-left:auto;color:var(--muted);text-align:right}
.loader{display:inline-block;width:14px;height:14px;border:2px solid var(--bg4);border-top-color:var(--blue);border-radius:50%;animation:spin .6s linear infinite;vertical-align:middle}
@keyframes spin{to{transform:rotate(360deg)}}
.empty{padding:22px;text-align:center;color:var(--muted)}
.prev{max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;color:var(--muted);font-size:11px}
.modal-overlay{position:fixed;inset:0;background:rgba(0,0,0,.7);display:none;place-items:center;z-index:1000;padding:16px}
.modal-overlay.open{display:grid}
.modal{background:var(--bg2);border:1px solid var(--border);border-radius:12px;padding:24px;max-width:560px;width:100%;max-height:90vh;overflow-y:auto}
.modal h3{font-size:16px;color:#fff;margin-bottom:10px}
.modal-body{font-size:13px;color:var(--text);margin-bottom:14px}
.modal-body ul{margin:8px 0 8px 18px;max-height:200px;overflow-y:auto}
.modal input[type=text]{width:100%;background:var(--bg3);border:1px solid var(--border);border-radius:6px;color:#fff;padding:9px;font-size:14px;margin-top:6px}
.modal-actions{display:flex;gap:10px;justify-content:flex-end;margin-top:16px}
.plugin-head{display:flex;gap:12px;align-items:center;flex-wrap:wrap;margin-bottom:10px}
.plugin-head h2{font-size:17px;color:#fff}
.click{cursor:pointer}
</style>
</head>
<body>
<div class="app">

  <div class="app-header">
    <div class="logo"><i class="fa-solid fa-broom"></i></div>
    <div>
      <h1>Solu Plugin Cleaner <span class="muted" style="font-size:12px"><?php echo VERSION_SCRIPT ?></span></h1>
      <p>Limpieza plugin por plugin · Tablas y wp_options con su peso · Respaldo automático</p>
    </div>
    <div class="hdr-right">
      <div class="badge-db">BD: <span><?= htmlspecialchars(DB_NAME) ?></span> | Prefijo: <span><?= htmlspecialchars(WP_PREFIX) ?></span></div>
    </div>
  </div>

  <div class="tabs">
    <button class="tab active" data-tab="plugins"><i class="fa-solid fa-plug"></i> Limpiar por plugin</button>
    <button class="tab" data-tab="maint"><i class="fa-solid fa-gauge-high"></i> Mantenimiento</button>
    <button class="tab" data-tab="backups"><i class="fa-solid fa-life-ring"></i> Respaldos</button>
  </div>

  <!-- ============ PANEL: PLUGINS ============ -->
  <div class="panel active" id="panel-plugins">
    <div class="card">
      <div class="card-title">1. Elige un plugin</div>
      <div class="card-sub">Filtra por estado y selecciona un plugin para ver sus tablas y sus registros en <code>wp_options</code> con su peso.</div>

      <div class="chips" id="chips"></div>

      <div class="bar">
        <select id="status-filter">
          <option value="">Todos los estados</option>
          <option value="active">✅ Activos</option>
          <option value="inactive">⚠️ Inactivos</option>
          <option value="uninstalled">🗑️ Desinstalados (restos)</option>
          <option value="unknown">❓ Tablas sin identificar</option>
        </select>
        <input type="text" id="plugin-search" placeholder="Buscar plugin…">
        <button class="btn btn-ghost btn-sm" id="btn-refresh"><i class="fa-solid fa-rotate-right"></i> Recargar</button>
      </div>
      <div class="bar">
        <select id="plugin-select"><option value="">— Selecciona un plugin —</option></select>
      </div>

      <div class="tbl-wrap" style="max-height:360px;overflow-y:auto;border:1px solid var(--border);border-radius:6px">
        <table>
          <thead><tr><th>Plugin</th><th>Estado</th><th class="r">Tablas</th><th class="r">Peso tablas</th><th class="r">Opciones</th><th class="r">Peso opciones</th><th class="r">Total</th></tr></thead>
          <tbody id="sum-tbody"><tr><td colspan="7" class="empty"><span class="loader"></span> Cargando…</td></tr></tbody>
        </table>
      </div>
    </div>

    <div class="card" id="detail" style="display:none">
      <div class="plugin-head">
        <h2 id="d-name"></h2>
        <span id="d-status"></span>
        <code class="muted" id="d-slug" style="font-size:11px"></code>
        <button class="btn btn-ghost btn-sm" style="margin-left:auto" id="btn-reload-detail"><i class="fa-solid fa-rotate-right"></i> Reanalizar</button>
      </div>
      <div id="d-alerts"></div>

      <div class="bar">
        <input type="text" id="extra-prefix" placeholder="¿Faltan elementos? Prefijo adicional a buscar (ej: yith_wcwl, llar_)">
        <button class="btn btn-ghost btn-sm" id="btn-extra"><i class="fa-solid fa-magnifying-glass"></i> Buscar también</button>
      </div>

      <!-- Tablas -->
      <div class="section-h">
        <h3><i class="fa-solid fa-database" style="color:var(--cyan)"></i> Tablas del plugin</h3>
        <span class="muted" id="d-tbl-total"></span>
      </div>
      <div class="sel-bar">
        <label><input type="checkbox" class="chk" id="tbl-all"> Seleccionar todas</label>
        <button class="btn btn-warning btn-sm" data-op="truncate"><i class="fa-solid fa-eraser"></i> Vaciar (TRUNCATE)</button>
        <button class="btn btn-danger btn-sm" data-op="drop"><i class="fa-solid fa-trash"></i> Eliminar tabla (DROP)</button>
        <button class="btn btn-ghost btn-sm" data-op="optimize"><i class="fa-solid fa-compress"></i> Optimizar</button>
        <span class="sel-info" id="tbl-sel-info">0 seleccionadas</span>
      </div>
      <div class="tbl-wrap">
        <table>
          <thead><tr><th style="width:34px"></th><th>Tabla</th><th class="r">Filas (aprox.)</th><th class="r">Peso</th><th>Tipo</th><th>Permitido</th></tr></thead>
          <tbody id="tbl-tbody"></tbody>
        </table>
      </div>

      <!-- Opciones -->
      <div class="section-h">
        <h3><i class="fa-solid fa-sliders" style="color:var(--yellow)"></i> Registros en <code><?= htmlspecialchars(WP_PREFIX) ?>options</code></h3>
        <span class="muted" id="d-opt-total"></span>
      </div>
      <div class="sel-bar">
        <label><input type="checkbox" class="chk" id="opt-all"> Seleccionar visibles</label>
        <select id="opt-filter" style="background:var(--bg2);border:1px solid var(--border);color:var(--text);border-radius:6px;padding:5px 8px">
          <option value="">Todas</option>
          <option value="deletable">Solo eliminables</option>
          <option value="transient">Solo transients</option>
          <option value="protected">Solo protegidas</option>
        </select>
        <button class="btn btn-danger btn-sm" id="btn-del-opts"><i class="fa-solid fa-trash"></i> Eliminar seleccionadas</button>
        <span class="sel-info" id="opt-sel-info">0 seleccionadas</span>
      </div>
      <div class="tbl-wrap">
        <table>
          <thead><tr><th style="width:34px"></th><th>option_name</th><th class="r">Peso</th><th>Autoload</th><th>Estado</th><th>Valor (vista previa)</th></tr></thead>
          <tbody id="opt-tbody"></tbody>
        </table>
      </div>

      <div class="log" id="d-log"></div>
    </div>
  </div>

  <!-- ============ PANEL: MANTENIMIENTO ============ -->
  <div class="panel" id="panel-maint">
    <div class="card">
      <div class="card-title">Mantenimiento general</div>
      <div class="card-sub">Operaciones seguras que no dependen de un plugin concreto.</div>
      <div class="chips" id="maint-chips"></div>
      <div class="bar">
        <button class="btn btn-primary btn-sm" id="btn-clean-expired"><i class="fa-solid fa-hourglass-end"></i> Borrar transients expirados</button>
        <button class="btn btn-ghost btn-sm" id="btn-maint-reload"><i class="fa-solid fa-rotate-right"></i> Recargar</button>
      </div>
      <div class="log" id="maint-log"></div>
    </div>
    <div class="card">
      <div class="card-title">Opciones con autoload más pesadas</div>
      <div class="card-sub">Se cargan en cada visita. Si una pertenece a un plugin que ya no usas, límpiala desde la pestaña "Limpiar por plugin".</div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>option_name</th><th>Dueño probable</th><th>Autoload</th><th class="r">Peso</th></tr></thead>
        <tbody id="maint-autoload"></tbody>
      </table></div>
    </div>
    <div class="card">
      <div class="card-title">Tablas más pesadas</div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>Tabla</th><th>Dueño probable</th><th class="r">Filas</th><th class="r">Peso</th><th class="r">Espacio libre</th></tr></thead>
        <tbody id="maint-tables"></tbody>
      </table></div>
    </div>
  </div>

  <!-- ============ PANEL: RESPALDOS ============ -->
  <div class="panel" id="panel-backups">
    <div class="card">
      <div class="card-title">Respaldos automáticos</div>
      <div class="card-sub">Cada vez que vacías/eliminas tablas u opciones se guarda un .sql en <code id="bk-dir"></code> (bloqueado al público). "Restaurar" vuelve a insertar lo borrado sin sobrescribir lo existente.</div>
      <div class="bar"><button class="btn btn-ghost btn-sm" id="btn-bk-reload"><i class="fa-solid fa-rotate-right"></i> Recargar</button></div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>Archivo</th><th>Fecha</th><th class="r">Tamaño</th><th>Acciones</th></tr></thead>
        <tbody id="bk-tbody"></tbody>
      </table></div>
      <div class="log" id="bk-log"></div>
    </div>
  </div>
</div>

<!-- MODAL CONFIRMACIÓN -->
<div class="modal-overlay" id="cf-modal">
  <div class="modal">
    <h3 id="cf-title"></h3>
    <div class="modal-body" id="cf-body"></div>
    <label id="cf-backup-wrap" style="display:flex;gap:8px;align-items:center;font-size:13px;margin-bottom:10px;cursor:pointer">
      <input type="checkbox" class="chk" id="cf-backup" checked> Crear respaldo .sql antes (recomendado)
    </label>
    <div id="cf-word-wrap" style="font-size:13px">Escribe <strong id="cf-word-label" style="color:var(--red)"></strong> para confirmar:
      <input type="text" id="cf-word" autocomplete="off">
    </div>
    <div class="modal-actions">
      <button class="btn btn-ghost" id="cf-cancel">Cancelar</button>
      <button class="btn btn-danger" id="cf-go">Confirmar</button>
    </div>
  </div>
</div>

<script>
const CSRF = <?= json_encode($CSRF) ?>;
const SELF = <?= json_encode(solu_self_url()) ?>;
const $ = id => document.getElementById(id);

let overview = [], current = null, currentSlug = '', currentExtra = '', statusChip = '';

const ST = {
  active:      ['Activo', 'tag-active'],
  inactive:    ['Inactivo', 'tag-inactive'],
  uninstalled: ['Desinstalado', 'tag-uninstalled'],
  unknown:     ['Sin identificar', 'tag-unknown'],
};
const GROUP_LABEL = { active:'✅ Plugins activos', inactive:'⚠️ Plugins inactivos', uninstalled:'🗑️ Restos de plugins desinstalados', unknown:'❓ Tablas sin plugin identificado' };

function esc(s){ return String(s ?? '').replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;'); }
function fmtB(b){ b = Number(b)||0; if (b>=1073741824) return (b/1073741824).toFixed(2)+' GB'; if (b>=1048576) return (b/1048576).toFixed(2)+' MB'; if (b>=1024) return (b/1024).toFixed(1)+' KB'; return b+' B'; }
function stTag(s){ const x = ST[s] || [s,'tag-unknown']; return `<span class="tag ${x[1]}">${x[0]}</span>`; }

async function api(action, data = {}) {
  const fd = new FormData();
  fd.append('action', action); fd.append('csrf', CSRF);
  for (const [k, v] of Object.entries(data)) {
    if (Array.isArray(v)) v.forEach(x => fd.append(k + '[]', x)); else fd.append(k, v);
  }
  const r = await fetch(SELF, { method:'POST', body:fd, credentials:'same-origin' });
  const t = await r.text();
  let j; try { j = JSON.parse(t); } catch(e) { throw new Error('Respuesta no válida del servidor (ver solu-cleaner-errors.log): ' + t.slice(0, 300)); }
  if (!j.success) { const e = new Error(j.message || 'Error'); e.data = j; throw e; }
  return j;
}

function logTo(el, ok, label, msg) {
  el.insertAdjacentHTML('afterbegin', `<div class="log-item"><span>${ok ? '✅' : '❌'}</span><code>${esc(label)}</code><span class="m">${esc(msg)}</span></div>`);
}

// ---------------- Tabs ----------------
document.querySelectorAll('.tab').forEach(b => b.addEventListener('click', () => {
  document.querySelectorAll('.tab').forEach(x => x.classList.toggle('active', x === b));
  document.querySelectorAll('.panel').forEach(p => p.classList.toggle('active', p.id === 'panel-' + b.dataset.tab));
  if (b.dataset.tab === 'maint') loadMaint();
  if (b.dataset.tab === 'backups') loadBackups();
}));

// ---------------- Confirmación ----------------
function confirmBox(o) {
  return new Promise(res => {
    $('cf-title').textContent = o.title;
    $('cf-body').innerHTML = o.html;
    $('cf-backup-wrap').style.display = o.backup ? '' : 'none';
    $('cf-backup').checked = true;
    $('cf-word-wrap').style.display = o.word ? '' : 'none';
    $('cf-word-label').textContent = o.word || '';
    $('cf-word').value = '';
    const go = $('cf-go');
    go.textContent = o.button || 'Confirmar';
    const check = () => { go.disabled = o.word ? $('cf-word').value.trim().toUpperCase() !== o.word : false; };
    $('cf-word').oninput = check; check();
    const close = v => { $('cf-modal').classList.remove('open'); go.onclick = null; $('cf-cancel').onclick = null; res(v); };
    go.onclick = () => close({ backup: $('cf-backup').checked });
    $('cf-cancel').onclick = () => close(null);
    $('cf-modal').classList.add('open');
    if (o.word) setTimeout(() => $('cf-word').focus(), 60);
  });
}

// ---------------- Overview ----------------
async function loadOverview(keepSelection = true) {
  $('sum-tbody').innerHTML = '<tr><td colspan="7" class="empty"><span class="loader"></span> Analizando plugins, tablas y opciones…</td></tr>';
  try {
    const r = await api('overview');
    overview = r.plugins;
    renderChips(); renderPluginList();
    if (keepSelection && currentSlug) $('plugin-select').value = currentSlug;
  } catch(e) {
    $('sum-tbody').innerHTML = `<tr><td colspan="7" class="empty" style="color:var(--red)">${esc(e.message)}</td></tr>`;
  }
}

function renderChips() {
  const cnt = { '':0, active:0, inactive:0, uninstalled:0, unknown:0 }, size = { '':0, active:0, inactive:0, uninstalled:0, unknown:0 };
  overview.forEach(p => { const b = p.tables_bytes + p.options_bytes; cnt[''] ++; cnt[p.status]++; size[''] += b; size[p.status] += b; });
  const labels = { '':'Todos', active:'Activos', inactive:'Inactivos', uninstalled:'Desinstalados', unknown:'Sin identificar' };
  const colors = { '':'#fff', active:'var(--green)', inactive:'var(--yellow)', uninstalled:'var(--red)', unknown:'#aab' };
  $('chips').innerHTML = Object.keys(labels).map(k => `
    <div class="chip ${statusChip === k ? 'on' : ''}" data-s="${k}">
      <div class="v" style="color:${colors[k]}">${cnt[k]}</div>
      <div class="l">${labels[k]} · ${fmtB(size[k])}</div>
    </div>`).join('');
  $('chips').querySelectorAll('.chip').forEach(c => c.onclick = () => {
    statusChip = c.dataset.s; $('status-filter').value = statusChip; renderChips(); renderPluginList();
  });
}

function filteredPlugins() {
  const st = $('status-filter').value, q = $('plugin-search').value.toLowerCase().trim();
  return overview.filter(p => (!st || p.status === st) && (!q || p.name.toLowerCase().includes(q) || p.slug.toLowerCase().includes(q)));
}

function renderPluginList() {
  const list = filteredPlugins();
  // Lista desplegable agrupada
  const sel = $('plugin-select');
  let html = '<option value="">— Selecciona un plugin (' + list.length + ') —</option>';
  ['active','inactive','uninstalled','unknown'].forEach(s => {
    const g = list.filter(p => p.status === s);
    if (!g.length) return;
    html += `<optgroup label="${GROUP_LABEL[s]} (${g.length})">` +
      g.map(p => `<option value="${esc(p.slug)}">${esc(p.name)} — ${fmtB(p.tables_bytes + p.options_bytes)}</option>`).join('') + '</optgroup>';
  });
  sel.innerHTML = html;
  if (currentSlug && list.some(p => p.slug === currentSlug)) sel.value = currentSlug;

  // Tabla resumen
  $('sum-tbody').innerHTML = list.length ? list.map(p => `
    <tr class="click" data-slug="${esc(p.slug)}">
      <td><strong style="color:#fff">${esc(p.name)}</strong>${p.version ? ' <span class="muted" style="font-size:11px">v' + esc(p.version) + '</span>' : ''}
          <br><code class="muted" style="font-size:11px">${esc(p.slug)}</code>${p.fuzzy && p.status !== 'unknown' ? ' <span class="tag tag-unknown" title="No está en el catálogo: detección por nombre">aprox.</span>' : ''}</td>
      <td>${stTag(p.status)}</td>
      <td class="r">${p.tables}</td><td class="r">${fmtB(p.tables_bytes)}</td>
      <td class="r">${p.options}</td><td class="r">${fmtB(p.options_bytes)}</td>
      <td class="r"><strong>${fmtB(p.tables_bytes + p.options_bytes)}</strong></td>
    </tr>`).join('') : '<tr><td colspan="7" class="empty">Sin resultados para este filtro.</td></tr>';
  $('sum-tbody').querySelectorAll('tr[data-slug]').forEach(tr => tr.onclick = () => selectPlugin(tr.dataset.slug, true));
}

$('status-filter').onchange = () => { statusChip = $('status-filter').value; renderChips(); renderPluginList(); };
$('plugin-search').oninput = renderPluginList;
$('btn-refresh').onclick = () => loadOverview();
$('plugin-select').onchange = e => { if (e.target.value) selectPlugin(e.target.value, false); };

// ---------------- Detalle ----------------
async function selectPlugin(slug, scroll) {
  if (slug !== currentSlug) { currentExtra = ''; $('extra-prefix').value = ''; $('d-log').innerHTML = ''; }
  currentSlug = slug;
  $('plugin-select').value = slug;
  $('detail').style.display = '';
  $('tbl-tbody').innerHTML = '<tr><td colspan="6" class="empty"><span class="loader"></span></td></tr>';
  $('opt-tbody').innerHTML = '';
  if (scroll) $('detail').scrollIntoView({ behavior:'smooth', block:'start' });
  try {
    current = await api('plugin_detail', { slug, extra: currentExtra });
    renderDetail();
  } catch(e) {
    $('tbl-tbody').innerHTML = `<tr><td colspan="6" class="empty" style="color:var(--red)">${esc(e.message)}</td></tr>`;
  }
}

function renderDetail() {
  const p = current.plugin;
  $('d-name').textContent = p.name + (p.version ? '  v' + p.version : '');
  $('d-status').innerHTML = stTag(p.status);
  $('d-slug').textContent = p.slug;

  const alerts = [];
  if (p.status === 'active') alerts.push(['info', '<strong>Plugin activo.</strong> Solo puedes vaciar sus tablas de logs/caché, optimizar tablas y borrar sus transients. Su configuración está protegida.']);
  if (p.status === 'inactive') alerts.push(['warn', '<strong>Plugin inactivo.</strong> Si lo vas a volver a usar, NO borres su configuración. Si no lo usarás, lo ideal es eliminarlo desde WordPress (muchos plugins borran sus datos al desinstalarse) y luego limpiar los restos aquí.']);
  if (p.status === 'uninstalled') alerts.push(['info', 'Restos de un plugin que ya no está instalado.']);
  if (p.status === 'unknown') alerts.push(['err', '<strong>No se pudo identificar a qué plugin pertenecen estas tablas.</strong> Verifica el nombre (búscalo en Google) antes de eliminar. Puede ser de un plugin activo no catalogado.']);
  if (p.fuzzy && p.status !== 'unknown') alerts.push(['warn', 'Detección <strong>aproximada</strong> por nombre del plugin o por prefijo adicional. Revisa cada elemento antes de borrar.']);
  $('d-alerts').innerHTML = alerts.map(a => `<div class="alert alert-${a[0]}"><i class="fa-solid fa-circle-info"></i><div>${a[1]}</div></div>`).join('');

  // Tablas
  const tb = current.tables;
  $('d-tbl-total').textContent = tb.length + ' tabla(s) · ' + fmtB(tb.reduce((s,t)=>s+t.bytes,0));
  $('tbl-all').checked = false;
  $('tbl-tbody').innerHTML = tb.length ? tb.map(t => {
    const type = t.is_lib ? '<span class="tag tag-lib">Compartida</span>' : (t.is_log ? '<span class="tag tag-log">Log / caché</span>' : '<span class="tag tag-unknown">Datos</span>');
    const perm = t.can_drop ? '<span style="color:var(--green)">Vaciar · Eliminar</span>' : (t.can_truncate ? '<span style="color:var(--cyan)">Solo vaciar</span>' : '<span style="color:var(--muted)">Solo optimizar</span>');
    return `<tr class="${!t.can_drop && !t.can_truncate ? 'dim' : ''}">
      <td><input type="checkbox" class="chk tbl-chk" value="${esc(t.name)}" data-bytes="${t.bytes}" data-drop="${t.can_drop?1:0}" data-trunc="${t.can_truncate?1:0}"></td>
      <td><code style="color:#fff">${esc(t.name)}</code>${t.note ? '<br><span class="muted" style="font-size:11px">' + esc(t.note) + '</span>' : ''}</td>
      <td class="r">${Number(t.rows).toLocaleString()}</td>
      <td class="r nowrap"><strong>${fmtB(t.bytes)}</strong>${t.free > 1048576 ? '<br><span class="muted" style="font-size:11px">' + fmtB(t.free) + ' libre</span>' : ''}</td>
      <td>${type}</td><td style="font-size:12px">${perm}</td></tr>`;
  }).join('') : '<tr><td colspan="6" class="empty">No se encontraron tablas para este plugin.</td></tr>';
  $('tbl-tbody').querySelectorAll('.tbl-chk').forEach(c => c.onchange = updTblSel);
  updTblSel();

  renderOptions();
}

function renderOptions() {
  const f = $('opt-filter').value;
  const all = current.options;
  $('d-opt-total').textContent = all.length + ' registro(s) · ' + fmtB(all.reduce((s,o)=>s+o.bytes,0));
  const list = all.filter(o => !f || (f === 'deletable' && o.can_delete) || (f === 'transient' && o.transient) || (f === 'protected' && !o.can_delete));
  $('opt-all').checked = false;
  $('opt-tbody').innerHTML = list.length ? list.map(o => {
    const state = o.transient ? '<span class="tag tag-log">Transient</span>'
               : (o.can_delete ? '<span class="tag tag-inactive">Eliminable</span>' : '<span class="tag tag-active" title="' + esc(o.note) + '">Protegida</span>');
    return `<tr class="${o.can_delete ? '' : 'dim'}">
      <td><input type="checkbox" class="chk opt-chk" value="${esc(o.option_name || o.name)}" data-bytes="${o.bytes}" ${o.can_delete ? '' : 'disabled title="' + esc(o.note) + '"'}></td>
      <td><code style="color:${o.can_delete ? '#fff' : 'var(--muted)'};font-size:12px">${esc(o.name)}</code>${!o.can_delete && o.note ? '<br><span class="muted" style="font-size:11px">' + esc(o.note) + '</span>' : ''}</td>
      <td class="r nowrap">${fmtB(o.bytes)}</td>
      <td class="muted" style="font-size:12px">${esc(o.autoload)}</td>
      <td>${state}</td>
      <td class="prev" title="${esc(o.preview)}">${esc(o.preview)}</td></tr>`;
  }).join('') : '<tr><td colspan="6" class="empty">No hay registros para este filtro.</td></tr>';
  $('opt-tbody').querySelectorAll('.opt-chk').forEach(c => c.onchange = updOptSel);
  updOptSel();
}

function selected(cls) { return [...document.querySelectorAll('.' + cls + ':checked')]; }
function updTblSel() { const s = selected('tbl-chk'); $('tbl-sel-info').textContent = s.length + ' seleccionada(s) · ' + fmtB(s.reduce((a,c)=>a+ +c.dataset.bytes,0)); }
function updOptSel() { const s = selected('opt-chk'); $('opt-sel-info').textContent = s.length + ' seleccionada(s) · ' + fmtB(s.reduce((a,c)=>a+ +c.dataset.bytes,0)); $('btn-del-opts').disabled = !s.length; }

$('tbl-all').onchange = e => { document.querySelectorAll('.tbl-chk').forEach(c => c.checked = e.target.checked); updTblSel(); };
$('opt-all').onchange = e => { document.querySelectorAll('.opt-chk:not(:disabled)').forEach(c => c.checked = e.target.checked); updOptSel(); };
$('opt-filter').onchange = renderOptions;
$('btn-reload-detail').onclick = () => selectPlugin(currentSlug, false);
$('btn-extra').onclick = () => { currentExtra = $('extra-prefix').value.trim(); selectPlugin(currentSlug, false); };
$('extra-prefix').onkeydown = e => { if (e.key === 'Enter') $('btn-extra').click(); };

// ---------------- Acciones sobre tablas ----------------
document.querySelectorAll('button[data-op]').forEach(b => b.onclick = () => doTableOp(b.dataset.op));

async function doTableOp(op) {
  const sel = selected('tbl-chk').map(c => ({ name:c.value, bytes:+c.dataset.bytes, drop:c.dataset.drop==='1', trunc:c.dataset.trunc==='1' }));
  if (!sel.length) { alert('Selecciona al menos una tabla.'); return; }
  const ok = sel.filter(s => op === 'drop' ? s.drop : op === 'truncate' ? s.trunc : true);
  const skip = sel.filter(s => !ok.includes(s));
  if (!ok.length) { alert('Ninguna de las tablas seleccionadas permite esta acción (están protegidas).'); return; }
  const total = ok.reduce((a,s)=>a+s.bytes,0);
  const titles = { truncate:'Vaciar tablas (TRUNCATE)', drop:'Eliminar tablas (DROP TABLE)', optimize:'Optimizar tablas' };
  const words = { truncate:'VACIAR', drop:'ELIMINAR', optimize:null };
  let html = `<p>Plugin: <strong>${esc(current.plugin.name)}</strong></p>
    <p>${ok.length} tabla(s) · <strong style="color:var(--red)">${fmtB(total)}</strong></p>
    <ul>${ok.map(s => `<li><code>${esc(s.name)}</code> — ${fmtB(s.bytes)}</li>`).join('')}</ul>`;
  if (op === 'truncate') html += '<p class="muted">Se borran todas las filas pero la tabla sigue existiendo.</p>';
  if (op === 'drop') html += '<p style="color:var(--red)">La tabla y todos sus datos desaparecen.</p>';
  if (skip.length) html += `<p class="muted">Se omiten ${skip.length} tabla(s) protegidas: ${skip.map(s => esc(s.name)).join(', ')}</p>`;
  const r = await confirmBox({ title: titles[op], html, word: words[op], backup: op !== 'optimize', button: titles[op] });
  if (!r) return;

  const log = $('d-log');
  for (const s of ok) {
    try {
      const res = await api('table_action', { slug: currentSlug, extra: currentExtra, op, table: s.name, backup: r.backup ? '1' : '0' });
      logTo(log, true, s.name, res.message + (res.backup ? ' · respaldo: ' + res.backup : ''));
    } catch(e) { logTo(log, false, s.name, e.message); }
  }
  await selectPlugin(currentSlug, false);
  loadOverview();
}

// ---------------- Acciones sobre opciones ----------------
$('btn-del-opts').onclick = async () => {
  const sel = selected('opt-chk').map(c => ({ name:c.value, bytes:+c.dataset.bytes }));
  if (!sel.length) return;
  const total = sel.reduce((a,s)=>a+s.bytes,0);
  const html = `<p>Plugin: <strong>${esc(current.plugin.name)}</strong></p>
    <p>${sel.length} registro(s) de <code>wp_options</code> · <strong style="color:var(--red)">${fmtB(total)}</strong></p>
    <ul>${sel.slice(0, 60).map(s => `<li><code>${esc(s.name)}</code> — ${fmtB(s.bytes)}</li>`).join('')}${sel.length > 60 ? '<li>…y ' + (sel.length-60) + ' más</li>' : ''}</ul>`;
  const r = await confirmBox({ title:'Eliminar registros de wp_options', html, word:'ELIMINAR', backup:true, button:'Eliminar registros' });
  if (!r) return;
  const log = $('d-log');
  try {
    const res = await api('delete_options', { slug: currentSlug, extra: currentExtra, names: sel.map(s => s.name), backup: r.backup ? '1' : '0' });
    logTo(log, true, res.deleted + ' opciones', 'Eliminadas (' + fmtB(res.bytes) + ')' + (res.backup ? ' · respaldo: ' + res.backup : ''));
    (res.skipped || []).forEach(s => logTo(log, false, s.name, 'Omitida: ' + s.reason));
  } catch(e) {
    logTo(log, false, 'wp_options', e.message);
    ((e.data && e.data.skipped) || []).forEach(s => logTo(log, false, s.name, 'Omitida: ' + s.reason));
  }
  await selectPlugin(currentSlug, false);
  loadOverview();
};

// ---------------- Mantenimiento ----------------
async function loadMaint() {
  $('maint-autoload').innerHTML = '<tr><td colspan="4" class="empty"><span class="loader"></span></td></tr>';
  $('maint-tables').innerHTML = '';
  try {
    const r = await api('maint_info');
    $('maint-chips').innerHTML = `
      <div class="chip"><div class="v" style="color:var(--yellow)">${r.expired}</div><div class="l">Transients expirados</div></div>
      <div class="chip"><div class="v">${r.transients.count}</div><div class="l">Transients · ${fmtB(r.transients.bytes)}</div></div>
      <div class="chip"><div class="v" style="color:${r.autoload.bytes > 1048576 ? 'var(--red)' : 'var(--green)'}">${fmtB(r.autoload.bytes)}</div><div class="l">Autoload total (${r.autoload.count} opciones) · ideal &lt; 1 MB</div></div>`;
    $('maint-autoload').innerHTML = r.top_autoload.map(o => `<tr>
      <td><code style="font-size:12px">${esc(o.n)}</code></td>
      <td style="font-size:12px">${o.core ? '<span class="tag tag-active">WordPress core</span>' : esc(o.owner || '¿?')}</td>
      <td class="muted">${esc(o.a)}</td><td class="r"><strong>${fmtB(o.b)}</strong></td></tr>`).join('');
    $('maint-tables').innerHTML = r.top_tables.map(t => `<tr>
      <td><code style="font-size:12px">${esc(t.n)}</code></td><td style="font-size:12px">${esc(t.owner || '¿?')}</td>
      <td class="r">${Number(t.r).toLocaleString()}</td><td class="r"><strong>${fmtB(t.b)}</strong></td><td class="r muted">${fmtB(t.f)}</td></tr>`).join('');
  } catch(e) {
    $('maint-autoload').innerHTML = `<tr><td colspan="4" class="empty" style="color:var(--red)">${esc(e.message)}</td></tr>`;
  }
}
$('btn-maint-reload').onclick = loadMaint;
$('btn-clean-expired').onclick = async () => {
  const r = await confirmBox({ title:'Borrar transients expirados', html:'<p>Elimina solo transients cuya fecha de expiración ya pasó (WordPress los regenera si los necesita). Es la misma limpieza que hace WordPress.</p>', word:null, backup:false, button:'Borrar expirados' });
  if (!r) return;
  try { const res = await api('maint_clean_expired'); logTo($('maint-log'), true, 'transients', res.message); }
  catch(e) { logTo($('maint-log'), false, 'transients', e.message); }
  loadMaint();
};

// ---------------- Respaldos ----------------
async function loadBackups() {
  $('bk-tbody').innerHTML = '<tr><td colspan="4" class="empty"><span class="loader"></span></td></tr>';
  try {
    const r = await api('backups_list');
    $('bk-dir').textContent = r.dir;
    $('bk-tbody').innerHTML = r.backups.length ? r.backups.map(b => `<tr>
      <td><code style="font-size:12px">${esc(b.name)}</code></td><td class="muted">${esc(b.time)}</td><td class="r">${fmtB(b.size)}</td>
      <td class="nowrap">
        <a class="btn btn-ghost btn-sm" href="${SELF}?download=${encodeURIComponent(b.name)}&csrf=${CSRF}"><i class="fa-solid fa-download"></i></a>
        <button class="btn btn-primary btn-sm" data-restore="${esc(b.name)}"><i class="fa-solid fa-clock-rotate-left"></i> Restaurar</button>
        <button class="btn btn-ghost btn-sm" data-del="${esc(b.name)}"><i class="fa-solid fa-trash"></i></button>
      </td></tr>`).join('') : '<tr><td colspan="4" class="empty">Aún no hay respaldos.</td></tr>';
    $('bk-tbody').querySelectorAll('[data-restore]').forEach(b => b.onclick = () => restoreBackup(b.dataset.restore));
    $('bk-tbody').querySelectorAll('[data-del]').forEach(b => b.onclick = () => deleteBackup(b.dataset.del));
  } catch(e) {
    $('bk-tbody').innerHTML = `<tr><td colspan="4" class="empty" style="color:var(--red)">${esc(e.message)}</td></tr>`;
  }
}
async function restoreBackup(name) {
  const r = await confirmBox({ title:'Restaurar respaldo', html:`<p><code>${esc(name)}</code></p><p>Recrea las tablas eliminadas y vuelve a insertar las filas/opciones borradas. No sobrescribe datos que ya existan.</p>`, word:null, backup:false, button:'Restaurar' });
  if (!r) return;
  try { const res = await api('backup_restore', { name }); logTo($('bk-log'), true, name, res.message); }
  catch(e) { logTo($('bk-log'), false, name, e.message); }
  if (overview.length) loadOverview();
}
async function deleteBackup(name) {
  if (!confirm('¿Borrar el archivo de respaldo ' + name + '?')) return;
  try { await api('backup_delete', { name }); logTo($('bk-log'), true, name, 'Respaldo eliminado'); }
  catch(e) { logTo($('bk-log'), false, name, e.message); }
  loadBackups();
}
$('btn-bk-reload').onclick = loadBackups;

loadOverview(false);
</script>
</body>
</html>