<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

final class DateUtilsTest extends WPTestCase
{
  public function test_format_date(): void
  {
    $this->assertSame('25/12/2026', solu_format_date('2026-12-25', 'd/m/Y'));
    $this->assertSame('', solu_format_date('no-es-fecha', 'd/m/Y'));
  }

  public function test_validate_date(): void
  {
    $this->assertTrue(solu_validate_date('2024-02-29'));
    $this->assertFalse(solu_validate_date('2023-02-29'));
    $this->assertTrue(solu_validate_date('29/02/2024', 'd/m/Y'));
  }

  public function test_date_difference(): void
  {
    $this->assertSame(31, solu_date_difference('2026-01-01', '2026-02-01'));
    $this->assertSame(0, solu_date_difference('basura', '2026-01-01'));
  }

  public function test_first_day_of_month(): void
  {
    $this->assertSame('2024-02-01', solu_first_day_of_month('2024-02-15'));
    $this->assertSame('', solu_first_day_of_month('basura'));
  }

  public function test_fecha_hora_peru_tiene_formato(): void
  {
    $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}_\d{2}:\d{2}:\d{2}$/', solu_get_date_hour_pe());
  }

  public function test_validate_currency_fields(): void
  {
    $this->assertTrue(solu_validate_currency_fields(['country' => 'PE', 'currency' => 'Sol', 'code' => 'PEN']));

    ob_start();
    $ok = solu_validate_currency_fields(['country' => 'PE', 'currency' => '', 'code' => 'PEN']);
    $html = ob_get_clean();

    $this->assertFalse($ok);
    $this->assertStringContainsString('son obligatorios', $html);
  }
}
