<?php
// Template: lista de registros de la tabla SOLU_CURRENCIES_EXCHANGE_TABLE
?>
<div class="wrap">
    <h1 class="wp-heading-inline">Lista de Monedas - <?php echo SOLU_CURRENCIES_EXCHANGE_VERSION?></h1>
    <a href="?page=solu-currencies-exchange&action=create" class="page-title-action">Agregar Nueva Moneda</a>
    <hr class="wp-header-end">
    <table class="wp-list-table widefat fixed striped">
        <thead>
            <tr>
                <th scope="col">ID</th>
                <th scope="col">Nombre</th>
                <th scope="col">Descripción</th>
                <th scope="col">Símbolo</th>
                <th scope="col">Código</th>
                <th scope="col">Valor</th>
                <th scope="col">Local <br> <span style="font-size: 0.7em">(Moneda principal Ecommerce)</span></th>
                <th scope="col">Orden</th>
                <th scope="col">Activo</th>
                <th scope="col">Acciones</th>
            </tr>
        </thead>
        <tbody>
            <?php
            $currencies = get_currencies();
            if (empty($currencies)) {
                echo '<tr><td colspan="10">No se encontraron monedas.</td></tr>';
            } else {
                global $solu_currencies;
                foreach ($currencies as $currency) {
                    $code      = $currency['currency_code'];
                    $image_url = $solu_currencies[$code]['image'] ?? '';
                    $img       = $image_url
                        ? sprintf('<%s src="%s" alt="%s" width="20">', 'img', esc_url($image_url), esc_attr($code))
                        : '';
                    echo '<tr>';
                    echo '<td>' . esc_html($currency['id']) . '</td>';
                    echo '<td>' . esc_html($currency['currency_name']) . '</td>';
                    echo '<td>' . esc_html($currency['currency_description']) . '</td>';
                    echo '<td>' . esc_html($currency['currency_symbol']) . '</td>';
                    echo '<td>' . esc_html($code) . ' ' . $img . '</td>';
                    echo '<td>' . esc_html($currency['currency_value']) . '</td>';
                    echo '<td>' . ($currency['currency_local'] ? '✅' : '-') . '</td>';
                    echo '<td>' . esc_html($currency['currency_order']) . '</td>';
                    echo '<td>' . ($currency['active'] ? '✅' : '-') . '</td>';
                    echo '<td>
                            <a href="?page=solu-currencies-exchange&action=edit&id=' . esc_attr($currency['id']) . '" class="button action">Editar</a>
                            <a href="?page=solu-currencies-exchange&action=delete&id=' . esc_attr($currency['id']) . '" class="button action">Borrar</a>
                          </td>';
                    echo '</tr>';
                }
            }
            ?>
        </tbody>
        <tfoot>
            <tr>
                <th scope="col">ID</th>
                <th scope="col">Nombre</th>
                <th scope="col">Descripción</th>
                <th scope="col">Símbolo</th>
                <th scope="col">Código</th>
                <th scope="col">Valor</th>
                <th scope="col">Local <br> <span style="font-size: 0.7em">(Moneda principal Ecommerce)</span></th>
                <th scope="col">Orden</th>
                <th scope="col">Activo</th>
                <th scope="col">Acciones</th>
            </tr>
        </tfoot>
    </table>
</div>
