<?php

require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/entities/SoluCurrenciesExchange.php';
require_once SOLU_CURRENCIES_EXCHANGE_PATH . 'includes/entities/SoluCurrencyAlternative.php';

/**
 * Guarda las monedas locales en un archivo JSON.
 *
 * Obtiene todas las monedas locales (`currency_local=1`) de la base de datos
 * y las guarda como objetos SoluCurrenciesExchange en un archivo JSON.
 *
 * @return array El contenido JSON generado.
 * @global wpdb $wpdb Instancia global de la base de datos de WordPress.
 */
function saveStorageTable()
{
    global $wpdb;
    $json_file = SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON;

    // Sin tablas del plugin no se consulta la BD (evita errores SQL en cada
    // petición); el aviso del admin indica cómo crearlas.
    if (function_exists('solu_currencies_exchange_tables_ok') && !solu_currencies_exchange_tables_ok()) {
        return array();
    }

    maybe_create_file($json_file);

    $table_name = SOLU_CURRENCIES_EXCHANGE_TABLE;
    $results = $wpdb->get_results("
        SELECT
            id,  currency_name, currency_description, currency_symbol, currency_code, currency_value, currency_local, currency_order
        FROM {$table_name}
        where  active=1 ", ARRAY_A);
    $data = array();
    foreach ((array) $results as $result) {
        $currency = new SoluCurrenciesExchange(
            $result['id'],
            '',
            '',
            $result['currency_name'],
            $result['currency_description'],
            $result['currency_symbol'],
            $result['currency_code'],
            $result['currency_value'],
            $result['currency_local'],
            $result['currency_order'],
            '',
            '',
            ''
        );
        $data[] = $currency;
    }
    $json = json_encode($data);
    file_put_contents($json_file, $json);
    return $data;
}

/**
 * Obtiene todas las monedas locales desde el archivo JSON.
 *
 * Lee el archivo JSON de almacenamiento. Si el archivo no existe o tiene más de 2 horas,
 * se regenera llamando a saveStorageTable().
 *
 * @return SoluCurrenciesExchange[] Un array de objetos SoluCurrenciesExchange.
 */
function getStorageTableAll()
{
    $json_file = SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON;

    $hours = (2 * 3600); // 2 horas en segundos

    // Cache válido: el archivo existe y es reciente (< 2 horas) → leer el JSON
    if (file_exists($json_file) && (time() - filemtime($json_file) < $hours)) {
        $data_array = json_decode((string) file_get_contents($json_file), true);

        // Si el JSON está vacío o dañado, se regenera desde la BD
        if (is_array($data_array) && !empty($data_array)) {
            return $data_array;
        }
    }

    // Cache inexistente, antiguo o inválido → consultar la BD y reescribir el JSON
    return saveStorageTable();
}

/**
 * Lee un campo de una fila, sea objeto o array.
 *
 * @param object|array $result La fila (objeto SoluCurrenciesExchange o array del JSON).
 * @param string $key El nombre del campo.
 * @return mixed El valor del campo, o null si no existe.
 */
function solu_currency_field($result, string $key)
{
    if (is_object($result)) {
        return $result->$key ?? null;
    }
    return $result[$key] ?? null;
}

/**
 * Construye un SoluCurrenciesExchange a partir de una fila (objeto o array).
 *
 * @param object|array $result La fila de origen.
 * @return SoluCurrenciesExchange
 */
function solu_currency_from_row($result): SoluCurrenciesExchange
{
    return new SoluCurrenciesExchange(
        solu_currency_field($result, 'id'),
        solu_currency_field($result, 'user_id'),
        solu_currency_field($result, 'username'),
        solu_currency_field($result, 'currency_name'),
        solu_currency_field($result, 'currency_description'),
        solu_currency_field($result, 'currency_symbol'),
        solu_currency_field($result, 'currency_code'),
        solu_currency_field($result, 'currency_value'),
        solu_currency_field($result, 'currency_local'),
        solu_currency_field($result, 'currency_order'),
        solu_currency_field($result, 'active'),
        solu_currency_field($result, 'created_at'),
        solu_currency_field($result, 'update_at')
    );
}

/**
 * Devuelve la primera moneda que cumpla la condición, o una vacía.
 *
 * @param callable $match Función que recibe una fila y devuelve true si coincide.
 * @return SoluCurrenciesExchange
 */
function solu_currency_find(callable $match): SoluCurrenciesExchange
{
    $allResults = getStorageTableAll();
    if (!is_array($allResults)) {
        return new SoluCurrenciesExchange();
    }
    foreach ($allResults as $result) {
        if ($match($result)) {
            return solu_currency_from_row($result);
        }
    }
    return new SoluCurrenciesExchange();
}

/**
 * Obtiene una moneda específica por su código.
 *
 * @param string $currency El código de la moneda a buscar (ej. 'USD').
 * @return SoluCurrenciesExchange La moneda encontrada, o un objeto vacío si no existe.
 */
function getStorageTableJsonRow($currency = 'USD'): SoluCurrenciesExchange
{
    return solu_currency_find(
        fn($r) => solu_currency_field($r, 'currency_code') === $currency
    );
}

/**
 * Obtiene la moneda marcada como local (currency_local = '1').
 *
 * @return SoluCurrenciesExchange La moneda local, o un objeto vacío si no hay.
 */
function getStorageTableJsonRowLocal(): SoluCurrenciesExchange
{
    return solu_currency_find(
        fn($r) => solu_currency_field($r, 'currency_local') === '1'
    );
}


/**
 * Guarda la moneda alternativa en un archivo JSON.
 *
 * Recibe un objeto SoluCurrencyAlternative y lo guarda en un archivo JSON.
 *
 * @param SoluCurrencyAlternative $data El objeto SoluCurrencyAlternative a guardar.
 * @return SoluCurrencyAlternative|WP_Error El objeto SoluCurrencyAlternative guardado, o un objeto WP_Error si hay un error.
 */
function saveStorageCurrencyAlternative(SoluCurrencyAlternative $data)
{
    maybe_create_file(SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON);
    if (!($data instanceof SoluCurrencyAlternative)) {
        return new WP_Error('invalid_data', __('El parámetro debe ser un objeto de tipo SoluCurrencyAlternative.', 'solu-currencies-exchange'));
    }
    $json = json_encode($data);
    file_put_contents(SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON, $json);
    return $data;
}

/**
 * Obtiene la moneda alternativa desde un archivo JSON.
 *
 * Lee el archivo JSON y devuelve el objeto SoluCurrencyAlternative.
 *
 * @return SoluCurrencyAlternative|null El objeto SoluCurrencyAlternative, o null si no se encuentra.
 */
function getStorageCurrencyAlternative()
{
    $json_file = SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON;

    if (!file_exists($json_file)) {
        return null;
    }

    $json = file_get_contents($json_file);
    $data = json_decode($json);

    if (empty($data)) {
        return null;
    }

    $currency = new SoluCurrencyAlternative(
        currency_alternative_code: $data->currency_alternative_code
    );

    return $currency;
}
/**
 * Crea un archivo si no existe y asigna permisos.
 *
 * @param string $filepath La ruta del archivo a crear.
 * @return bool True si el archivo se creó o ya existía, false si hubo un error.
 */
function maybe_create_file( $filepath ) {
    $dir = dirname( $filepath );
    if ( ! is_dir( $dir ) ) {
        $mkdir = @mkdir( $dir, 0755, true ); // Crea el directorio recursivamente
        if ( ! $mkdir ) {
            // Log de error si no se pudo crear el directorio
            wp_die(
                'No se pudo crear el directorio: ' . $dir,
                "Personalizado del Plugin:".SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN, // Título de la página de error
                array(
                    'response'  => 500, // Código de estado HTTP (ej. 500 Internal Server Error)
                    'back_link' => true // Muestra un enlace para volver a la página anterior
                )
            );
            return false;
        }
    }
    if ( ! file_exists( $filepath ) ) {
        $file = fopen( $filepath, 'w' );
        if ( $file ) {
            fclose( $file );
			$chmod = @chmod( $filepath, 0640 );
            if ( $chmod ) {
                return true;
            } else {
                // Log de error si no se pudieron establecer los permisos
                wp_die(
                    'No se pudieron establecer los permisos para el archivo: ' . $filepath,
                    "Personalizado del Plugin:".SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN, // Título de la página de error
                    array(
                        'response'  => 500, // Código de estado HTTP (ej. 500 Internal Server Error)
                        'back_link' => true // Muestra un enlace para volver a la página anterior
                    )
                );
                return false;
            }
        } else {
            // Log de error si no se pudo crear el archivo
             wp_die(
                'No se pudo crear el archivo: ' . $filepath,
                "Personalizado del Plugin:".SOLU_CURRENCIES_EXCHANGE_NAME_PLUGIN, // Título de la página de error
                array(
                    'response'  => 500, // Código de estado HTTP (ej. 500 Internal Server Error)
                    'back_link' => true // Muestra un enlace para volver a la página anterior
                )
            );
            return false;
        }
    }
    return true; // El archivo ya existe
}
