<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

final class LogUtilsTest extends WPTestCase
{
  public function test_info_va_solo_al_log_general(): void
  {
    solu_log('hola');
    $this->assertStringContainsString('INFO: hola', $this->logContent());
    $this->assertFileDoesNotExist(ABSPATH . '/solu_log_error.log');
  }

  public function test_error_tambien_va_al_log_de_errores(): void
  {
    solu_log('fallo', 'error');
    $this->assertStringContainsString('ERROR: fallo', file_get_contents(ABSPATH . '/solu_log_error.log'));
  }

  public function test_nivel_invalido_y_arrays(): void
  {
    solu_log(['a' => 1], 'critico');
    $this->assertStringContainsString('INFO: {"a":1}', $this->logContent());
  }
}
