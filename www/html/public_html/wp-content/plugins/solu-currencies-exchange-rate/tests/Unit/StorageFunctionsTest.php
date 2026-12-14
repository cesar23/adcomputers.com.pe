<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use SoluCurrenciesExchange;
use SoluCurrencyAlternative;

final class StorageFunctionsTest extends WPTestCase
{
  /** Filas como las devuelve $wpdb->get_results(..., ARRAY_A) */
  private function filasDb(): array
  {
    return [
        ['id' => '1', 'currency_name' => 'Sol', 'currency_description' => '', 'currency_symbol' => 'S/', 'currency_code' => 'PEN', 'currency_value' => '1', 'currency_local' => '1', 'currency_order' => '1'],
        ['id' => '2', 'currency_name' => 'Dólar', 'currency_description' => '', 'currency_symbol' => '$', 'currency_code' => 'USD', 'currency_value' => '3.75', 'currency_local' => '0', 'currency_order' => '2'],
    ];
  }

  /** Escribe el JSON de monedas con una antigüedad dada (en segundos). */
  private function escribirJsonMonedas(int $antiguedad): void
  {
    $filas = array_map(fn($f) => $f + ['user_id' => '', 'username' => '', 'active' => '', 'created_at' => '', 'update_at' => ''], $this->filasDb());
    maybe_create_file(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON);
    file_put_contents(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON, json_encode($filas));
    touch(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON, time() - $antiguedad);
  }

  public function test_maybe_create_file_crea_carpeta_y_archivo(): void
  {
    $f = WP_CONTENT_DIR . '/uploads/solu-currencies-storage/nuevo/prueba.json';
    $this->assertTrue(maybe_create_file($f));
    $this->assertFileExists($f);
    $this->assertTrue(maybe_create_file($f), 'Si ya existe devuelve true');
    unlink($f);
    rmdir(dirname($f));
  }

  public function test_save_storage_table_guarda_json_desde_la_bd(): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_results')
        ->once()
        ->with(\Mockery::pattern('/FROM wp_solu_currencies_exchange\s+where\s+active=1/'), ARRAY_A)
        ->andReturn($this->filasDb());

    $data = saveStorageTable();

    $this->assertCount(2, $data);
    $this->assertInstanceOf(SoluCurrenciesExchange::class, $data[1]);
    $this->assertSame('USD', $data[1]->currency_code);
    $json = json_decode(file_get_contents(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON), true);
    $this->assertSame('3.75', $json[1]['currency_value']);
  }

  /** $wpdb simulado que cuenta las consultas a la BD. */
  private function wpdbQueCuenta(int &$consultas): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_results')->andReturnUsing(function () use (&$consultas) {
      $consultas++;
      return $this->filasDb();
    });
  }

  public function test_cache_fresco_lee_el_json_sin_consultar_la_bd(): void
  {
    $this->escribirJsonMonedas(60); // 1 minuto
    $consultas = 0;
    $this->wpdbQueCuenta($consultas);

    $usd = getStorageTableJsonRow('USD');
    $local = getStorageTableJsonRowLocal();
    $noExiste = getStorageTableJsonRow('EUR');

    $this->assertSame(0, $consultas, 'Con cache fresco no se debe tocar la BD');
    $this->assertSame('3.75', $usd->currency_value);
    $this->assertSame('PEN', $local->currency_code);
    $this->assertNull($noExiste->currency_code);
  }

  public function test_cache_antiguo_regenera_desde_la_bd(): void
  {
    $this->escribirJsonMonedas(3 * 3600); // 3 horas
    $consultas = 0;
    $this->wpdbQueCuenta($consultas);

    $data = getStorageTableAll();

    $this->assertSame(1, $consultas);
    $this->assertCount(2, $data);
    clearstatcache();
    $this->assertLessThan(5, time() - filemtime(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON), 'El JSON se reescribe');
  }

  public function test_sin_archivo_regenera_desde_la_bd(): void
  {
    $consultas = 0;
    $this->wpdbQueCuenta($consultas);

    $usd = getStorageTableJsonRow('USD');

    $this->assertSame(1, $consultas);
    $this->assertSame('3.75', $usd->currency_value);
    $this->assertFileExists(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON);
  }

  public function test_json_vacio_o_danado_regenera_desde_la_bd(): void
  {
    maybe_create_file(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON);
    file_put_contents(SOLU_CURRENCIES_EXCHANGE_STORAGE_JSON, '{no es json');
    $consultas = 0;
    $this->wpdbQueCuenta($consultas);

    $data = getStorageTableAll();

    $this->assertSame(1, $consultas);
    $this->assertCount(2, $data);
  }

  public function test_moneda_alternativa_ida_y_vuelta(): void
  {
    $this->assertNull(getStorageCurrencyAlternative(), 'Sin archivo devuelve null');

    saveStorageCurrencyAlternative(new SoluCurrencyAlternative('USD'));
    $alt = getStorageCurrencyAlternative();

    $this->assertInstanceOf(SoluCurrencyAlternative::class, $alt);
    $this->assertSame('USD', $alt->currency_alternative_code);
  }

  public function test_moneda_alternativa_archivo_vacio_devuelve_null(): void
  {
    maybe_create_file(SOLU_CURRENCY_ALTERNATIVE_STORAGE_JSON);
    $this->assertNull(getStorageCurrencyAlternative());
  }
}
