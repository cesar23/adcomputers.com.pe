<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

/**
 * Base de todas las pruebas: activa Brain Monkey, deja limpio $wpdb,
 * los JSON de storage y los logs entre pruebas.
 */
abstract class WPTestCase extends TestCase
{
  use MockeryPHPUnitIntegration;

  protected function setUp(): void
  {
    parent::setUp();
    Monkey\setUp();
    $this->limpiarArchivos();
  }

  protected function tearDown(): void
  {
    $this->limpiarArchivos();
    unset($GLOBALS['wpdb']);
    Monkey\tearDown();
    parent::tearDown();
  }

  /** Instala un $wpdb simulado (Mockery) y lo devuelve. */
  protected function fakeWpdb(): \Mockery\MockInterface
  {
    $wpdb = \Mockery::mock('wpdb');
    $wpdb->prefix = 'wp_';
    $wpdb->last_error = '';
    $GLOBALS['wpdb'] = $wpdb;

    // Por defecto las tablas del plugin existen (SHOW TABLES LIKE ...).
    // Cada prueba puede redefinirlo; byDefault() deja que la prueba lo pise.
    $wpdb->shouldReceive('esc_like')->andReturnUsing(fn($s) => $s)->byDefault();
    $wpdb->shouldReceive('prepare')->andReturn('SQL')->byDefault();
    $wpdb->shouldReceive('get_col')->andReturn([
      SOLU_CURRENCIES_EXCHANGE_TABLE,
      SOLU_CURRENCIES_EXCHANGE_TABLE_LOG,
    ])->byDefault();
    // Reinicia la cache estática de solu_currencies_exchange_tables_ok()
    solu_currencies_exchange_tables_ok(true);

    return $wpdb;
  }

  protected function logContent(): string
  {
    $f = ABSPATH . '/solu_log.log';
    return file_exists($f) ? (string) file_get_contents($f) : '';
  }

  private function limpiarArchivos(): void
  {
    foreach ([SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON, SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON] as $f) {
      if (file_exists($f)) {
        unlink($f);
      }
    }
    foreach (glob(ABSPATH . '/solu_log*') ?: [] as $f) {
      unlink($f);
    }
  }
}
