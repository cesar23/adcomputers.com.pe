<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use SoluCurrenciesExchange;
use SoluCurrencyAlternative;

final class EntitiesTest extends WPTestCase
{
  public function test_moneda_valores_por_defecto(): void
  {
    $c = new SoluCurrenciesExchange();
    $this->assertNull($c->id);
    $this->assertNull($c->currency_code);
    $this->assertSame(0, $c->currency_order);
    $this->assertSame(0, $c->active);
  }

  public function test_moneda_asigna_todos_los_campos(): void
  {
    $c = new SoluCurrenciesExchange(1, 2, 'admin', 'Dólar', 'desc', '$', 'USD', '3.75', '0', 1, 1, 'c', 'u');
    $this->assertSame(
      [1, 2, 'admin', 'Dólar', 'desc', '$', 'USD', '3.75', '0', 1, 1, 'c', 'u'],
      array_values(get_object_vars($c))
    );
  }

  public function test_moneda_alternativa(): void
  {
    $this->assertSame('USD', (new SoluCurrencyAlternative('USD'))->currency_alternative_code);
    $this->assertNull((new SoluCurrencyAlternative())->currency_alternative_code);
  }
}
