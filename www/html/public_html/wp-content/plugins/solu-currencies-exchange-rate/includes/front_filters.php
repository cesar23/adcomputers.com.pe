<?php




function solu_currencies_exchange_woocommerce_price_format($price, WC_Product $product)
{

  $currency_storage_local = getStorageTableJsonRowLocal();
  $currency_storage_alternative = solu_currencies_exchange_get_alternative_row();

  // Sin moneda local o sin moneda alternativa válida (tabla vacía o inexistente,
  // moneda alternativa no definida, tasa en 0) → precio original de WooCommerce
  if (!solu_currencies_exchange_rows_valid($currency_storage_local, $currency_storage_alternative)) {
    return $price;
  }

        // Para las páginas de listado, llamar a la otra función
        return solu_show_product_price_list($product, $currency_storage_local, $currency_storage_alternative);

}

