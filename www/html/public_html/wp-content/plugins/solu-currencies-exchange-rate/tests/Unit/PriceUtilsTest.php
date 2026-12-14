<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;

final class PriceUtilsTest extends WPTestCase
{
  public function test_format_currency(): void
  {
    $this->assertSame('$1,234.56', solu_format_currency(1234.56));
    $this->assertSame('S/ 1.234,56', solu_format_currency(1234.56, 'S/ ', 2, ',', '.'));
  }

  #[DataProvider('numerosFormateados')]
  public function test_parse_formatted_number(string $entrada, float $esperado): void
  {
    $this->assertEqualsWithDelta($esperado, solu_parse_formatted_number($entrada), 0.0001);
  }

  public static function numerosFormateados(): array
  {
    return [
      'americano'            => ['1,234.56', 1234.56],
      'europeo'              => ['1.234,56', 1234.56],
      'coma decimal'         => ['12,5', 12.5],
      'coma de miles'        => ['1,234', 1234.0],
      'varias comas de miles' => ['1,234,567', 1234567.0],
      'simple'               => ['99.90', 99.9],
      'con espacios'         => ['  45  ', 45.0],
      'vacio'                => ['', 0.0],
      'solo espacios'        => ['   ', 0.0],
    ];
  }

  public function test_parse_formatted_number_rechaza_infinito(): void
  {
    $this->expectException(InvalidArgumentException::class);
    solu_parse_formatted_number('1e999');
  }

  public function test_aumentar_porcentaje(): void
  {
    $this->assertEqualsWithDelta(105.0, solu_increase_amount_by_percentage(100, 5), 0.0001);
    $this->assertEqualsWithDelta(100.0, solu_increase_amount_by_percentage(100, 0), 0.0001);
  }

  public function test_aumentar_porcentaje_valida_negativos(): void
  {
    $this->expectException(InvalidArgumentException::class);
    solu_increase_amount_by_percentage(-1, 5);
  }

  public function test_aumentar_porcentaje_valida_porcentaje_negativo(): void
  {
    $this->expectException(InvalidArgumentException::class);
    solu_increase_amount_by_percentage(100, -5);
  }

  public function test_disminuir_porcentaje(): void
  {
    $this->assertEqualsWithDelta(90.0, solu_decrease_amount_by_percentage(100, 10), 0.0001);
    $this->assertEqualsWithDelta(0.0, solu_decrease_amount_by_percentage(100, 100), 0.0001);
  }

  public function test_disminuir_porcentaje_valida_monto_negativo(): void
  {
    $this->expectException(InvalidArgumentException::class);
    solu_decrease_amount_by_percentage(-1, 10);
  }

  public function test_disminuir_porcentaje_valida_rango(): void
  {
    $this->expectException(InvalidArgumentException::class);
    solu_decrease_amount_by_percentage(100, 150);
  }

  public function test_convertir_moneda(): void
  {
    $this->assertEqualsWithDelta(375.0, solu_convert_currency(100, 3.75), 0.0001);
  }
}
