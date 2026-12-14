<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use SoluCurrenciesExchange;

final class ThemeFunctionsTest extends WPTestCase
{
  private function moneda(string $codigo, string $valor): SoluCurrenciesExchange
  {
    return new SoluCurrenciesExchange(currency_code: $codigo, currency_value: $valor);
  }

  public function test_precio_alternativo_desde_soles_divide(): void
  {
    $precio = getAlternativeCurrencyPrice('375', $this->moneda('PEN', '1'), $this->moneda('USD', '3.75'));
    $this->assertEqualsWithDelta(100.0, $precio, 0.0001);
  }

  public function test_precio_alternativo_desde_otra_moneda_multiplica(): void
  {
    $precio = getAlternativeCurrencyPrice(100, $this->moneda('USD', '1'), $this->moneda('PEN', '3.75'));
    $this->assertEqualsWithDelta(375.0, $precio, 0.0001);
  }

  public function test_tasa_cero_devuelve_el_precio_y_registra_error(): void
  {
    $precio = getAlternativeCurrencyPrice(50, $this->moneda('PEN', '1'), $this->moneda('USD', '0'));
    $this->assertEqualsWithDelta(50.0, $precio, 0.0001);
    $this->assertStringContainsString('currency_value is zero for currency code: USD', $this->logContent());
  }

  public function test_tabla_de_precios_con_descuento(): void
  {
    $html = renderTablePrice('regular_price', 'S/', '$', '500.00', '133.33', '400.00', '106.67');

    $this->assertStringContainsString('<span class="price_sale">S/ 400.00 ($ 106.67)</span>', $html);
    $this->assertStringContainsString('<span class="regular-price">S/ 500.00 ($ 133.33)</span>', $html);
    // +5 % con tarjeta
    $this->assertStringContainsString('S/ 420.00 ($ 112.00)', $html);
  }

  public function test_tabla_de_precios_sin_descuento_y_miles(): void
  {
    $html = renderTablePrice('', 'S/', '$', '', '', '1,500.00', '400.00');

    $this->assertStringNotContainsString('regular-price', $html);
    $this->assertStringContainsString('S/ 1,575.00 ($ 420.00)', $html);
  }
}
