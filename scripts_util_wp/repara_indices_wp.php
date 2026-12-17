<?php
/**
 * ============================================================================
 * SCRIPT DE REPARACIÓN Y OPTIMIZACIÓN DE BASE DE DATOS WORDPRESS
 * ============================================================================
 *
 * PROPÓSITO PRINCIPAL:
 * Script de mantenimiento automatizado para reparar y optimizar tablas de
 * WordPress/WooCommerce, corrigiendo problemas comunes de estructura de BD.
 *
 * ============================================================================
 * ALCANCE: 🌐 TODA LA BASE DE DATOS (no solo tablas wp_*)
 * ============================================================================
 *
 * FUNCIONALIDADES PRINCIPALES:
 *
 * 1.  CORRIGE VALORES PREDETERMINADOS INVÁLIDOS
 *    - Ajusta DEFAULT de columnas según tipo de dato
 *    - Reemplaza valores NULL problemáticos
 *    - Tipos afectados: TIMESTAMP, DATETIME, DATE, INT, BIGINT
 *    - Excluye: TEXT, BLOB, VARCHAR, CHAR, ENUM, SET, JSON, GEOMETRY
 *
 * 2. ✅ CORRIGE FECHAS INVÁLIDAS (0000-00-00)
 *    - WordPress/MySQL no soporta fechas '0000-00-00'
 *    - Reemplaza por '1970-01-02 00:00:00' en tablas críticas
 *    - Tablas afectadas:
 *      • wp_wc_order_stats (date_paid, date_completed)
 *      • wp_actionscheduler_actions (scheduled_date_gmt)
 *      • wp_posts (post_date, post_date_gmt, post_modified, post_modified_gmt)
 *      • wp_users (user_registered)
 *
 * 3. ✅ AGREGA AUTO_INCREMENT A CLAVES PRIMARIAS
 *    - Detecta PRIMARY KEY sin AUTO_INCREMENT
 *    - Agrega AUTO_INCREMENT automáticamente
 *    - ESTRATEGIA: Lista negra (agrega a todas excepto 4 tablas)
 *    - Respeta lista de exclusión (tablas especiales):
 *      • wp_wc_category_lookup
 *      • users_auth
 *      • wp_wc_product_attributes_lookup
 *       wp_wc_reserved_stock
 *
 * 4. ✅ CONVIERTE TABLAS A InnoDB
 *    - Motor recomendado para WordPress
 *    - Soporta transacciones y claves foráneas
 *    - Convierte desde MyISAM, MEMORY, etc.
 *    - Aplica a: TODAS las tablas de la BD
 *
 * 5. ✅ NORMALIZA CHARSET Y COLLATION
 *    - Convierte todo a utf8mb4_unicode_ci
 *    - Estándar de WordPress desde versión 4.2
 *    - Aplica a: TODAS las tablas de la BD
 *
 * 6. ️ ELIMINA TABLAS DE PLUGINS OBSOLETOS (DROP TABLE)
 *    - Patrones de tablas eliminadas:
 *      • wp_wf* (Wordfence)
 *      • wp_pmxi_* (WP All Import)
 *      • wp_yoast_* (Yoast SEO)
 *      • wp_litespeed_* (LiteSpeed Cache)
 *      • wp_gf_*, wp_rg_* (Gravity Forms)
 *      • wp_ewwwio_* (EWWW Image Optimizer)
 *       wp_mclean_* (Plugin de limpieza)
 *      • wp_mailchimp_carts (MailChimp)
 *      • wp_xcloner_scheduler (XCloner)
 *      • wp_snippets (Code Snippets)
 *      • wp_mphb_* (Hotel Booking)
 *
 * 7. 🧹 VACÍA TABLAS TEMPORALES/LOGS (DELETE)
 *    - Libera espacio en disco eliminando contenido
 *    - Tablas vaciadas:
 *      • wp_actionscheduler_actions
 *      • wp_actionscheduler_claims
 *      • wp_aiowps_debug_log
 *      • wp_aiowps_audit_log
 *      • wp_snippets
 *
 * 8. ⊘ IGNORA TABLAS PROBLEMÁTICAS
 *    - No procesa (skip completo):
 *      • wp_dgwt_wcas_var_index
 *      • wp_fbv_attachment_folder
 *      • wp_wfblockediplog
 *       wp_wfconfig
 *      • wp_wfcrawlers
 *      • wp_wffilemods
 *      • wp_wflivetraffichuman
 *      • wp_wflocs
 *      • wp_wfls_role_counts
 *      • wp_wfls_settings
 *      • wp_wfnotifications
 *      • wp_wfreversecache
 *      • wp_wftrafficrates
 *      • wp_loginizer_logs
 *
 * ============================================================================
 * ORDEN DE EJECUCIÓN POR TABLA:
 * ============================================================================
 * 1. Verificar si está en TABLAS_IGNORAR → Skip
 * 2. Verificar si coincide con TABLAS_ELIMINAR_PLUGINS → DROP TABLE
 * 3. vaciarTabla() → DELETE (si está en TABLAS_VACIAR)
 * 4. actualizarFechasInvalidas() → UPDATE fechas 0000-00-00
 * 5. corregirValoresPredeterminados() → ALTER TABLE DEFAULT
 * 6. normalizarCharset() → ALTER TABLE CONVERT TO utf8mb4
 * 7. convertirAInnoDB() → ALTER TABLE ENGINE=InnoDB
 * 8. verificarEstructuraClavePrimaria() → ALTER TABLE AUTO_INCREMENT
 *
 * ============================================================================
 * CARACTERÍSTICAS TÉCNICAS:
 * ============================================================================
 * - Funciona standalone (sin WordPress cargado)
 * - Compatible con CLI y navegador web
 * - Interfaz HTML moderna con tema oscuro
 * - Muestra SQL ejecutado en tiempo real
 * - Contador de progreso (tabla X de Y)
 * - Medición de tiempo de ejecución
 *
 * ============================================================================
 * ️ ADVERTENCIAS DE SEGURIDAD:
 * ============================================================================
 * - ⚠️ Credenciales hardcodeadas (CAMBIAR antes de usar)
 * - ⚠️ Ejecuta ALTER TABLE (puede ser LENTO en tablas grandes)
 * - ⚠ DROP TABLE sin confirmación para plugins
 * - ⚠️ DELETE sin WHERE para tablas en TABLAS_VACIAR
 * - ⚠️ Usar SOLO en desarrollo o con backup previo
 * - ⚠️ No tiene rollback automático
 * - ⚠️ Modifica TODAS las tablas de la BD (no solo wp_*)
 *
 * ============================================================================
 * CUÁNDO USAR ESTE SCRIPT:
 * ============================================================================
 * ✅ Necesitas limpieza completa de la base de datos
 * ✅ Quieres eliminar tablas de plugins desinstalados
 * ✅ Necesitas normalizar charset/motor de TODAS las tablas
 * ✅ Tu BD tiene problemas generales de estructura
 * ✅ Migración desde servidor con configuración diferente
 * ✅ Después de importar dump SQL de otra BD
 *
 * ============================================================================
 * CUÁNDO NO USAR ESTE SCRIPT:
 * ============================================================================
 * ❌ Producción sin backup reciente
 * ❌ BD con tablas personalizadas críticas
 * ❌ Solo necesitas arreglar AUTO_INCREMENT (usa el otro script)
 * ❌ No tienes tiempo para esperar ALTER TABLE en tablas grandes
 *
 * @author  César
 * @version 2.0
 * @date    2025
 */

// ============================================================================
// DETECCIÓN DE ENTORNO Y CONFIGURACIÓN DE SALIDA
// ============================================================================



// Detectar si se ejecuta desde CLI o navegador web
define('IS_CLI', php_sapi_name() === 'cli');

// Configurar salida según el entorno
if (!IS_CLI) {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reparación de Base de Datos WordPress</title>
    <style>
        * { margin: 0; padding: 0; box-sizing: border-box; }
        body {
            font-family: "Consolas", "Monaco", "Courier New", monospace;
            background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
            padding: 20px;
            line-height: 1.6;
        }
        .container {
            max-width: 1200px;
            margin: 0 auto;
            background: #1e1e1e;
            border-radius: 12px;
            box-shadow: 0 10px 40px rgba(0,0,0,0.3);
            overflow: hidden;
        }
        .header {
            background: linear-gradient(135deg, #4CAF50 0%, #45a049 100%);
            color: white;
            padding: 30px;
            text-align: center;
        }
        .header h1 {
            font-size: 28px;
            margin-bottom: 10px;
            text-shadow: 2px 2px 4px rgba(0,0,0,0.3);
        }
        .header p {
            font-size: 14px;
            opacity: 0.9;
        }
        .output {
            padding: 30px;
            color: #e0e0e0;
            font-size: 14px;
            overflow-x: auto;
        }
        .success { color: #4CAF50; font-weight: bold; }
        .error { color: #f44336; font-weight: bold; }
        .warning { color: #ff9800; font-weight: bold; }
        .info { color: #2196F3; font-weight: bold; }
        .highlight { color: #ffeb3b; font-weight: bold; }
        .separator {
            color: #666;
            margin: 15px 0;
            border-top: 1px solid #333;
        }
        .separator-major {
            color: #888;
            margin: 20px 0;
            border-top: 2px solid #444;
        }
        .table-name {
            color: #64B5F6;
            font-weight: bold;
            background: rgba(100, 181, 246, 0.1);
            padding: 2px 6px;
            border-radius: 3px;
        }
        .sql-box {
            background: #2d2d2d;
            border-left: 4px solid #4CAF50;
            padding: 15px;
            margin: 10px 0;
            border-radius: 4px;
            overflow-x: auto;
        }
        .sql-box code {
            color: #a9b7c6;
            font-size: 13px;
        }
        .counter {
            display: inline-block;
            background: rgba(76, 175, 80, 0.2);
            color: #4CAF50;
            padding: 2px 8px;
            border-radius: 4px;
            font-weight: bold;
            margin-right: 10px;
        }
        .footer {
            background: #2d2d2d;
            color: #888;
            padding: 20px;
            text-align: center;
            font-size: 12px;
        }
    </style>
</head>
<body>
    <div class="container">
        <div class="header">
            <h1>🔧 Reparación y Optimización de Base de Datos WordPress</h1>
            <p>Script automatizado de mantenimiento y corrección de tablas</p>
        </div>
        <div class="output"><pre>';
}

// Definir constante de salto de línea según entorno
define('LINE_BREAK', IS_CLI ? PHP_EOL : "<br>");

// ============================================================================
// CONFIGURACIÓN DE LA BASE DE DATOS
// ============================================================================

const DB_HOST = 'localhost';
const DB_USER = 'navd_store';
const DB_PASS = 'cesar203';
const DB_NAME = 'navd_store';

// Bases de datos alternativas (descomentar según necesidad)
// const DB_NAME = 'ferr_ferrechincha';
// const DB_NAME = 'web_test';
// const DB_NAME = 'peru_perustore';

// ============================================================================
// CONFIGURACIÓN DE TABLAS
// ============================================================================

/**
 * Tablas que serán ignoradas completamente (no se procesarán)
 */
const TABLAS_IGNORAR = [
    'wp_dgwt_wcas_var_index',
    'wp_fbv_attachment_folder',
    'wp_wfblockediplog',
    'wp_wfconfig',
    'wp_wfcrawlers',
    'wp_wffilemods',
    'wp_wflivetraffichuman',
    'wp_wflocs',
    'wp_wfls_role_counts',
    'wp_wfls_settings',
    'wp_wfnotifications',
    'wp_wfreversecache',
    'wp_wftrafficrates',
    'wp_loginizer_logs'
];

/**
 * Tablas que NO deben tener AUTO_INCREMENT
 * (por requerimientos específicos de WordPress/WooCommerce)
 */
const TABLAS_NO_AUTO_INCREMENT = [
    'wp_wc_category_lookup',
    'users_auth',
    'wp_wc_product_attributes_lookup',
    'wp_wc_reserved_stock'
];

/**
 * Tablas que se vaciarán completamente (DELETE)
 */
const TABLAS_VACIAR = [
    'wp_actionscheduler_actions',
    'wp_actionscheduler_claims',
    'wp_aiowps_debug_log',
    'wp_aiowps_audit_log',
    'wp_snippets'
];

/**
 * Patrones de tablas de plugins que se eliminarán (DROP TABLE)
 */
const TABLAS_ELIMINAR_PLUGINS = [
    'wp_wf*',              // Wordfence
    'wp_pmxi_*',           // WP All Import
    'wp_yoast_*',          // Yoast SEO
    'wp_litespeed_*',      // LiteSpeed Cache
    'wp_gf_*',             // Gravity Forms
    'wp_rg_*',             // Gravity Forms
    'wp_ewwwio_*',         // EWWW Image Optimizer
    'wp_mclean_*',         // Plugin de limpieza
    'wp_mailchimp_carts',  // MailChimp
    'wp_xcloner_scheduler',// XCloner
    'wp_snippets',         // Code Snippets
    'wp_mphb_*'            // Hotel Booking
];

// ============================================================================
// CONEXIÓN A LA BASE DE DATOS
// ============================================================================

$conn = new mysqli(DB_HOST, DB_USER, DB_PASS, DB_NAME);

if ($conn->connect_error) {
    die("❌ ERROR: No se pudo conectar a la base de datos.\n   Detalle: {$conn->connect_error}\n");
}

$conn->set_charset('utf8mb4');

output_success("✓ Conexión exitosa a la base de datos '" . DB_NAME . "'");
output_separator_major();

// ============================================================================
// FUNCIONES DE UTILIDAD Y FORMATEO
// ============================================================================

/**
 * Formatea y muestra texto de éxito
 */
function output_success($text) {
    if (IS_CLI) {
        echo $text . LINE_BREAK;
    } else {
        echo '<span class="success">' . htmlspecialchars($text) . '</span>' . LINE_BREAK;
    }
}

/**
 * Formatea y muestra texto de error
 */
function output_error($text) {
    if (IS_CLI) {
        echo $text . LINE_BREAK;
    } else {
        echo '<span class="error">' . htmlspecialchars($text) . '</span>' . LINE_BREAK;
    }
}

/**
 * Formatea y muestra texto de advertencia
 */
function output_warning($text) {
    if (IS_CLI) {
        echo $text . LINE_BREAK;
    } else {
        echo '<span class="warning">' . htmlspecialchars($text) . '</span>' . LINE_BREAK;
    }
}

/**
 * Formatea y muestra texto informativo
 */
function output_info($text) {
    if (IS_CLI) {
        echo $text . LINE_BREAK;
    } else {
        echo '<span class="info">' . htmlspecialchars($text) . '</span>' . LINE_BREAK;
    }
}

/**
 * Formatea y muestra texto resaltado
 */
function output_highlight($text) {
    if (IS_CLI) {
        echo $text . LINE_BREAK;
    } else {
        echo '<span class="highlight">' . htmlspecialchars($text) . '</span>' . LINE_BREAK;
    }
}

/**
 * Formatea y muestra texto normal
 */
function output_text($text) {
    echo htmlspecialchars($text) . LINE_BREAK;
}

/**
 * Formatea y muestra nombre de tabla
 */
function output_table_name($tableName) {
    if (IS_CLI) {
        echo "`$tableName`";
    } else {
        echo '<span class="table-name">' . htmlspecialchars($tableName) . '</span>';
    }
}

/**
 * Muestra un separador menor
 */
function output_separator() {
    if (IS_CLI) {
        echo "───────────────────────────────────────────────────────────────" . LINE_BREAK . LINE_BREAK;
    } else {
        echo '<div class="separator"></div>';
    }
}

/**
 * Muestra un separador mayor
 */
function output_separator_major() {
    if (IS_CLI) {
        echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━" . LINE_BREAK . LINE_BREAK;
    } else {
        echo '<div class="separator-major"></div>';
    }
}

/**
 * Muestra código SQL formateado
 */
function output_sql($sql) {
    if (IS_CLI) {
        echo "    ═══════════════════════════════════════════════════════════════" . LINE_BREAK;
        echo "    SQL: {$sql}" . LINE_BREAK;
        echo "    ══════════════════════════════════════════════════════════════" . LINE_BREAK;
    } else {
        echo '<div class="sql-box"><code>' . htmlspecialchars($sql) . '</code></div>';
    }
}

/**
 * Ejecuta una consulta SQL y muestra el resultado
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $query Consulta SQL a ejecutar
 * @param string $tableName Nombre de la tabla (para mensajes)
 * @return bool Verdadero si la consulta fue exitosa
 */
function ejecutarConsulta($conn, $query, $tableName)
{
    output_sql($query);

    if ($conn->query($query) === TRUE) {
        output_success("    ✓ Tabla `$tableName` actualizada correctamente");
        return true;
    } else {
        output_error("    ✗ Error en tabla `$tableName`: {$conn->error}");
        return false;
    }
}

// ============================================================================
// FUNCIONES DE ACTUALIZACIÓN DE DATOS
// ============================================================================

/**
 * Actualiza valores de fecha inválidos (0000-00-00) en tablas específicas
 *
 * Corrige fechas con formato inválido '0000-00-00' reemplazándolas por
 * '1970-01-02 00:00:00' en tablas de WordPress y WooCommerce.
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla a procesar
 * @return void
 */
function actualizarFechasInvalidas($conn, $tableName)
{
    // Mapeo de tablas y sus columnas de fecha que necesitan corrección
    $actualizaciones = [
        'wp_wc_order_stats' => [
            "UPDATE `$tableName` SET `date_paid` = '1970-01-02 00:00:00' WHERE `date_paid` LIKE '0000-00-00%'",
            "UPDATE `$tableName` SET `date_completed` = '1970-01-02 00:00:00' WHERE `date_completed` LIKE '0000-00-00%'"
        ],
        'wp_actionscheduler_actions' => [
            "UPDATE `$tableName` SET `scheduled_date_gmt` = '1970-01-02 00:00:00' WHERE `scheduled_date_gmt` LIKE '0000-00-00%'"
        ],
        'wp_posts' => [
            "UPDATE `$tableName` SET `post_date` = '1970-01-02 00:00:00' WHERE `post_date` LIKE '0000-00-00%'",
            "UPDATE `$tableName` SET `post_date_gmt` = '1970-01-02 00:00:00' WHERE `post_date_gmt` LIKE '0000-00-00%'",
            "UPDATE `$tableName` SET `post_modified` = '1970-01-02 00:00:00' WHERE `post_modified` LIKE '0000-00-00%'",
            "UPDATE `$tableName` SET `post_modified_gmt` = '1970-01-02 00:00:00' WHERE `post_modified_gmt` LIKE '0000-00-00%'"
        ],
        'wp_users' => [
            "UPDATE `$tableName` SET `user_registered` = '1970-01-02 00:00:00' WHERE `user_registered` LIKE '0000-00-00%'"
        ]
    ];

    if (isset($actualizaciones[$tableName])) {
        output_info("  ➜ Corrigiendo fechas inválidas...");
        foreach ($actualizaciones[$tableName] as $query) {
            ejecutarConsulta($conn, $query, $tableName);
        }
    }
}

// ============================================================================
// FUNCIONES DE LIMPIEZA Y ELIMINACIÓN
// ============================================================================

/**
 * Vacía el contenido de tablas específicas (DELETE)
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @return void
 */
function vaciarTabla($conn, $tableName)
{
    if (!in_array($tableName, TABLAS_VACIAR)) {
        return;
    }

    output_info("  ➜ Vaciando contenido de la tabla...");
    $query = "DELETE FROM `$tableName` WHERE 1=1";
    ejecutarConsulta($conn, $query, $tableName);
}

/**
 * Elimina una tabla de la base de datos (DROP TABLE)
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla a eliminar
 * @return void
 */
function eliminarTabla($conn, $tableName)
{
    $query = "SHOW TABLES LIKE '$tableName'";
    $result = $conn->query($query);

    if ($result && $result->num_rows > 0) {
        $deleteQuery = "DROP TABLE `$tableName`";
        ejecutarConsulta($conn, $deleteQuery, $tableName);
    }
}

// ============================================================================
// FUNCIONES DE CONVERSIÓN Y NORMALIZACIÓN
// ============================================================================

/**
 * Convierte una tabla al motor InnoDB si no lo es
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @return void
 */
function convertirAInnoDB($conn, $tableName)
{
    $query = "SHOW TABLE STATUS WHERE Name = '$tableName'";
    $result = $conn->query($query);

    if (!$result || $result->num_rows === 0) {
        output_warning("  ⚠ No se pudo obtener información de la tabla");
        return;
    }

    $row = $result->fetch_assoc();
    $engine = trim($row['Engine']);

    if (strcasecmp($engine, 'InnoDB') !== 0) {
        output_info("  ➜ Convirtiendo a motor InnoDB (actual: $engine)...");
        $alterQuery = "ALTER TABLE `$tableName`
                       ENGINE=InnoDB,
                       DEFAULT CHARSET=utf8mb4,
                       COLLATE=utf8mb4_unicode_520_ci";
        ejecutarConsulta($conn, $alterQuery, $tableName);
    } else {
        output_success("  ✓ Motor InnoDB ya configurado");
    }
}

/**
 * Convierte el charset y collation de una tabla a utf8mb4_unicode_ci
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @return void
 */
function normalizarCharset($conn, $tableName)
{
    $query = "SHOW TABLE STATUS WHERE Name = '$tableName'";
    $result = $conn->query($query);

    if (!$result || $result->num_rows === 0) {
        output_warning("   No se pudo obtener información de la tabla");
        return;
    }

    $row = $result->fetch_assoc();
    $collation = trim($row['Collation']);

    if (strcasecmp($collation, 'utf8mb4_unicode_ci') !== 0) {
        output_info("  ➜ Normalizando charset/collation (actual: $collation)...");
        $alterQuery = "ALTER TABLE `$tableName`
                       CONVERT TO CHARACTER SET utf8mb4
                       COLLATE utf8mb4_unicode_ci";
        ejecutarConsulta($conn, $alterQuery, $tableName);
    } else {
        output_success("  ✓ Charset/Collation ya normalizado");
    }
}

// ============================================================================
// FUNCIONES DE VERIFICACIÓN Y CORRECCIÓN DE ESTRUCTURA
// ============================================================================

/**
 * Corrige valores predeterminados inválidos en las columnas de una tabla
 *
 * Ajusta valores DEFAULT de columnas que no sean VARCHAR, TEXT, BLOB,
 * AUTO_INCREMENT o PRIMARY KEY, estableciendo defaults apropiados según
 * el tipo de dato.
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @return void
 */
function corregirValoresPredeterminados($conn, $tableName)
{
    $query = "SHOW COLUMNS FROM `$tableName`";
    $result = $conn->query($query);

    if (!$result || $result->num_rows === 0) {
        output_warning("  ⚠ No se pudo obtener información de las columnas");
        return;
    }

    $modificaciones = [];

    while ($column = $result->fetch_assoc()) {
        $columnName = $column['Field'];
        $columnType = strtolower($column['Type']);
        $extra = $column['Extra'];
        $primaryKey = $column['Key'];

        // Lista de tipos que NO pueden tener DEFAULT o que deben ser ignorados
        $tiposExcluidos = [
            'text', 'tinytext', 'mediumtext', 'longtext',     // Tipos TEXT
            'blob', 'tinyblob', 'mediumblob', 'longblob',     // Tipos BLOB
            'json',                                            // Tipo JSON
            'geometry', 'point', 'linestring', 'polygon',     // Tipos GEOMETRY
            'varchar', 'char', 'enum', 'set'                  // Tipos que ya manejan DEFAULT bien
        ];

        // Saltar columnas que no necesitan corrección
        if (strpos($extra, 'auto_increment') !== false || strpos($primaryKey, 'PRI') !== false) {
            continue;
        }

        // Verificar si el tipo de columna debe ser excluido
        $debeExcluir = false;
        foreach ($tiposExcluidos as $tipoExcluido) {
            if (strpos($columnType, $tipoExcluido) !== false) {
                $debeExcluir = true;
                break;
            }
        }

        if ($debeExcluir) {
            continue;
        }

        // Determinar el valor DEFAULT apropiado según el tipo
        if (strpos($columnType, 'timestamp') !== false || strpos($columnType, 'datetime') !== false) {
            $default = 'CURRENT_TIMESTAMP';
        } elseif (strpos($columnType, 'date') !== false) {
            $default = "'1970-01-01'";
        } else {
            $default = '0';
        }

        // Usar el tipo original (con mayúsculas) para la consulta
        $modificaciones[] = "CHANGE `$columnName` `$columnName` {$column['Type']} NULL DEFAULT $default";
    }

    if (!empty($modificaciones)) {
        output_info("   Corrigiendo valores predeterminados de columnas...");
        $queryModifi = "ALTER TABLE `$tableName` " . implode(', ', $modificaciones);
        ejecutarConsulta($conn, $queryModifi, $tableName);
    }
}

/**
 * Verifica y corrige la estructura de la clave primaria de una tabla
 *
 * Comprueba si la tabla tiene clave primaria y si tiene AUTO_INCREMENT.
 * Si no tiene AUTO_INCREMENT, lo agrega automticamente (excepto para
 * tablas en la lista de exclusión).
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @return void
 */
function verificarEstructuraClavePrimaria($conn, $tableName)
{
    // Verificar si la tabla está en la lista de exclusión
    if (in_array($tableName, TABLAS_NO_AUTO_INCREMENT)) {
        output_warning("  ⊘ Tabla excluida de AUTO_INCREMENT (configuración especial)");
        return;
    }

    $structureQuery = "SHOW COLUMNS FROM `$tableName`";
    $structureResult = $conn->query($structureQuery);

    if (!$structureResult || $structureResult->num_rows === 0) {
        output_warning("   No se pudo obtener la estructura de la tabla");
        return;
    }

    $primaryKey = [
        'exists' => false,
        'name' => null,
        'type' => null,
        'hasAutoIncrement' => false,
        'maxValue' => null
    ];

    // Buscar la clave primaria
    while ($column = $structureResult->fetch_assoc()) {
        if (strpos($column['Key'], 'PRI') !== false) {
            $primaryKey['exists'] = true;
            $primaryKey['name'] = $column['Field'];
            $primaryKey['type'] = $column['Type'];
            $primaryKey['hasAutoIncrement'] = strpos($column['Extra'], 'auto_increment') !== false;
            break;
        }
    }

    if (!$primaryKey['exists']) {
        output_warning("  ⚠ La tabla no tiene clave primaria");
        return;
    }

    // Obtener el valor máximo de la clave primaria
    $maxQuery = "SELECT MAX(`{$primaryKey['name']}`) AS max_value FROM `$tableName`";
    $maxResult = $conn->query($maxQuery);
    if ($maxResult && $maxRow = $maxResult->fetch_assoc()) {
        $primaryKey['maxValue'] = $maxRow['max_value'];
    }

    // Mostrar información de la clave primaria
    output_highlight("  🔑 PRIMARY KEY: `{$primaryKey['name']}` ({$primaryKey['type']})");

    if ($primaryKey['hasAutoIncrement']) {
        output_success("  ✓ AUTO_INCREMENT: Sí");
    } else {
        output_warning("  ✗ AUTO_INCREMENT: No");
    }

    if ($primaryKey['maxValue'] !== null) {
        output_info("  📊 Valor máximo actual: {$primaryKey['maxValue']}");
    }

    // Agregar AUTO_INCREMENT si no está configurado
    if (!$primaryKey['hasAutoIncrement']) {
        output_info("  ➜ Agregando AUTO_INCREMENT...");
        agregarAutoIncrement($conn, $tableName, $primaryKey['name'], $primaryKey['type'], $primaryKey['maxValue']);
    }
}

/**
 * Agrega AUTO_INCREMENT a una clave primaria
 *
 * @param mysqli $conn Conexión a la base de datos
 * @param string $tableName Nombre de la tabla
 * @param string $primaryKeyName Nombre de la columna PRIMARY KEY
 * @param string $typeColumn Tipo de dato de la columna
 * @param int|null $maxPrimaryKeyValue Valor máximo actual
 * @return void
 */
function agregarAutoIncrement($conn, $tableName, $primaryKeyName, $typeColumn, $maxPrimaryKeyValue)
{
    // Verificar si el tipo ya incluye UNSIGNED
    if (stripos($typeColumn, 'UNSIGNED') !== false) {
        $alterQuery = "ALTER TABLE `$tableName`
                       CHANGE `$primaryKeyName` `$primaryKeyName` $typeColumn NOT NULL AUTO_INCREMENT";
    } else {
        $alterQuery = "ALTER TABLE `$tableName`
                       CHANGE `$primaryKeyName` `$primaryKeyName` $typeColumn UNSIGNED NOT NULL AUTO_INCREMENT";
    }

    ejecutarConsulta($conn, $alterQuery, $tableName);
}

// ============================================================================
// FUNCIÓN PRINCIPAL DE PROCESAMIENTO
// ============================================================================

/**
 * Procesa todas las tablas de la base de datos aplicando las correcciones
 *
 * @param mysqli $conn Conexión a la base de datos
 * @return void
 */
function procesarTablas($conn)
{
    $query = "SHOW TABLES";
    $result = $conn->query($query);

    if (!$result || $result->num_rows === 0) {
        output_warning("⚠ No se encontraron tablas en la base de datos");
        return;
    }

    $totalTablas = $result->num_rows;
    $contador = 0;

    output_highlight("📊 Total de tablas encontradas: $totalTablas");
    echo LINE_BREAK;

    while ($row = $result->fetch_array()) {
        $tableName = $row[0];
        $contador++;

        // Verificar si la tabla está en la lista de ignoradas
        if (in_array($tableName, TABLAS_IGNORAR)) {
            if (IS_CLI) {
                echo "[$contador/$totalTablas] ⊘ Tabla `$tableName` - IGNORADA" . LINE_BREAK;
            } else {
                echo '<span class="counter">[' . $contador . '/' . $totalTablas . ']</span>';
                echo '<span class="warning">⊘ Tabla </span>';
                output_table_name($tableName);
                echo '<span class="warning"> - IGNORADA</span>' . LINE_BREAK;
            }
            output_separator();
            continue;
        }

        if (IS_CLI) {
            echo "[$contador/$totalTablas] 📋 Procesando tabla: `$tableName`" . LINE_BREAK;
        } else {
            echo '<span class="counter">[' . $contador . '/' . $totalTablas . ']</span>';
            echo '<span class="info">📋 Procesando tabla: </span>';
            output_table_name($tableName);
            echo LINE_BREAK;
        }

        // Verificar si debe eliminarse (patrones de plugins)
        if (preg_match('/^wp_/', $tableName)) {
            foreach (TABLAS_ELIMINAR_PLUGINS as $pattern) {
                if (fnmatch($pattern, $tableName)) {
                    output_error("  🗑️  Eliminando tabla de plugin obsoleto...");
                    eliminarTabla($conn, $tableName);
                    output_separator();
                    continue 2;
                }
            }
        }

        // Aplicar correcciones en orden
        vaciarTabla($conn, $tableName);
        actualizarFechasInvalidas($conn, $tableName);
        corregirValoresPredeterminados($conn, $tableName);
        normalizarCharset($conn, $tableName);
        convertirAInnoDB($conn, $tableName);
        verificarEstructuraClavePrimaria($conn, $tableName);

        output_separator();
    }

    output_separator_major();
    output_success("✓ Procesamiento completado: $totalTablas tablas procesadas");
}

// ============================================================================
// EJECUCIÓN DEL SCRIPT
// ============================================================================

// Iniciar medición de tiempo
$tiempoInicio = microtime(true);

procesarTablas($conn);

// Calcular tiempo de ejecución
$tiempoFin = microtime(true);
$tiempoTotal = round($tiempoFin - $tiempoInicio, 2);

// Cerrar conexión
$conn->close();
output_separator_major();
output_success("✓ Conexin cerrada correctamente");
output_info("⏱️  Tiempo total de ejecución: {$tiempoTotal} segundos");

// Cerrar HTML si se ejecuta desde navegador
if (!IS_CLI) {
    echo '</pre></div>
        <div class="footer">
            <p><strong>Script de Reparación de Base de Datos WordPress</strong></p>
            <p>Desarrollado por César | Versión 2.0 | ' . date('Y-m-d H:i:s') . '</p>
            <p>Tiempo de ejecución: ' . $tiempoTotal . ' segundos</p>
        </div>
    </div>
</body>
</html>';
}
