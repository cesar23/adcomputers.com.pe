<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use Brain\Monkey\Functions;

final class FunctionsTest extends WPTestCase
{
  public function test_activacion_crea_tablas_y_opciones(): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_charset_collate')->andReturn('DEFAULT CHARSET=utf8mb4');
    $wpdb->shouldReceive('query')->once()->with(\Mockery::pattern('/CREATE TABLE IF NOT EXISTS wp_solu_currencies_exchange \(/'));
    Functions\expect('dbDelta')->once()->with(\Mockery::pattern('/wp_solu_currencies_exchange_log/'));
    Functions\when('get_option')->justReturn('');
    Functions\expect('update_option')->once()->with('solu_currencies_exchange_shorten_title', 'off');
    Functions\expect('update_option')->once()->with('solu_currencies_exchange_version', '2.3.0');

    solu_currencies_exchange_plugin_activation();
    $this->addToAssertionCount(1);
  }

  public function test_set_options_respeta_valor_existente(): void
  {
    Functions\when('get_option')->justReturn('on');
    Functions\expect('update_option')->once()->with('solu_currencies_exchange_version', '2.3.0');

    set_options();
    $this->addToAssertionCount(1);
  }

  public function test_desactivacion_borra_opciones_y_registra_log(): void
  {
    Functions\expect('delete_option')->once()->with('solu_currencies_exchange_version');
    Functions\expect('delete_option')->once()->with('solu_currencies_exchange_shorten_title');

    solu_currencies_exchange_plugin_disable();

    $this->assertStringContainsString('Desactivacion plugin:solu_currencies_exchange', $this->logContent());
  }

  public function test_delete_table_borra_las_dos_tablas(): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('query')->once()->with('DROP TABLE IF EXISTS wp_solu_currencies_exchange');
    $wpdb->shouldReceive('query')->once()->with('DROP TABLE IF EXISTS wp_solu_currencies_exchange_log');

    delete_table();
    $this->addToAssertionCount(1);
  }

  public function test_galeria_de_producto(): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('prepare')->andReturn('SQL');
    $wpdb->shouldReceive('get_var')->with('SQL')->andReturn('10,11,12', null);

    $this->assertSame(['10', '11', '12'], get_product_image_gallery(5));
    $this->assertNull(get_product_image_gallery(6));
  }

  public function test_save_log_db_table_inserta_registro(): void
  {
    $wpdb = $this->fakeWpdb();
    Functions\when('wp_get_current_user')->justReturn((object) ['user_login' => 'cesar', 'ID' => 7]);

    $insertado = null;
    $wpdb->shouldReceive('insert')->once()->andReturnUsing(function ($tabla, $datos) use (&$insertado) {
      $insertado = [$tabla, $datos];
      return 1;
    });

    save_log_db_table('cambio', ['usd' => 3.75]);

    $this->assertSame('wp_solu_currencies_exchange_log', $insertado[0]);
    $this->assertSame('cesar', $insertado[1]['username']);
    $this->assertSame(7, $insertado[1]['user_id']);
    $this->assertSame('{"usd":3.75}', $insertado[1]['data']);
  }

  public function test_columnas_del_log_coinciden_con_la_tabla(): void
  {
    // Cada columna que usa save_log_db_table() debe existir en la tabla _log
    // que crea create_tables(); si no, el INSERT falla en MySQL sin avisar.
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_charset_collate')->andReturn('');
    $wpdb->shouldReceive('query');
    $sqlLog = '';
    Functions\when('dbDelta')->alias(function ($sql) use (&$sqlLog) {
      $sqlLog = $sql;
    });
    create_tables();

    $faltan = array_filter(['user_id', 'username', 'label', 'data', 'data_php', 'created_at'],
      fn($col) => !preg_match('/^\s*`?' . $col . '`?\s/m', $sqlLog));

    $this->assertSame([], array_values($faltan), 'Columnas que faltan en la tabla _log');
  }
}
