<?php

declare(strict_types=1);

namespace SoluCurrencies\Tests\Unit;

use Brain\Monkey\Functions;
use SoluCurrenciesExchange;
use SoluCurrencyAlternative;

/**
 * Validación de tablas del plugin: si faltan, el admin muestra un error con
 * el botón "Crear tablas ahora" y el front no rompe los precios.
 */
final class TablesValidationTest extends WPTestCase
{
  protected function setUp(): void
  {
    parent::setUp();
    Functions\stubEscapeFunctions();
    Functions\stubTranslationFunctions();
    Functions\when('sanitize_key')->returnArg();
    Functions\when('wp_unslash')->returnArg();
    Functions\when('admin_url')->alias(fn($p = '') => 'http://localhost/wp-admin/' . $p);
    Functions\when('wp_nonce_field')->justReturn('<input type="hidden" name="_wpnonce" value="abc">');
  }

  protected function tearDown(): void
  {
    unset($_GET['solu_currencies_tables']);
    parent::tearDown();
  }

  /** $wpdb simulado donde SHOW TABLES devuelve solo las tablas indicadas. */
  private function wpdbConTablas(array $tablas): \Mockery\MockInterface
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_col')->andReturn($tablas);
    solu_currencies_exchange_tables_ok(true);
    return $wpdb;
  }

  private function noticeHtml(): string
  {
    ob_start();
    solu_currencies_exchange_tables_notice();
    return (string) ob_get_clean();
  }

  // ---------------------------------------------------------------
  // Detección
  // ---------------------------------------------------------------

  public function test_detecta_las_dos_tablas_faltantes(): void
  {
    $wpdb = $this->wpdbConTablas([]);
    $wpdb->shouldReceive('prepare')->with('SHOW TABLES LIKE %s', 'wp_solu_currencies_exchange%')->andReturn('SQL');

    $this->assertSame(
      ['wp_solu_currencies_exchange', 'wp_solu_currencies_exchange_log'],
      solu_currencies_exchange_missing_tables()
    );
    $this->assertFalse(solu_currencies_exchange_tables_ok(true));
  }

  public function test_detecta_solo_la_tabla_de_log_faltante(): void
  {
    $this->wpdbConTablas(['wp_solu_currencies_exchange']);

    $this->assertSame(['wp_solu_currencies_exchange_log'], solu_currencies_exchange_missing_tables());
  }

  public function test_tablas_completas(): void
  {
    $this->wpdbConTablas(['wp_solu_currencies_exchange', 'wp_solu_currencies_exchange_log']);

    $this->assertSame([], solu_currencies_exchange_missing_tables());
    $this->assertTrue(solu_currencies_exchange_tables_ok(true));
  }

  public function test_tables_ok_guarda_el_resultado_en_la_peticion(): void
  {
    $wpdb = $this->fakeWpdb();
    $wpdb->shouldReceive('get_col')->once()->andReturn([]);

    $this->assertFalse(solu_currencies_exchange_tables_ok(true));
    $this->assertFalse(solu_currencies_exchange_tables_ok(), 'La segunda llamada no vuelve a consultar');
  }

  // ---------------------------------------------------------------
  // Aviso en el admin
  // ---------------------------------------------------------------

  public function test_aviso_de_error_con_tablas_faltantes_y_boton(): void
  {
    $this->wpdbConTablas([]);
    Functions\when('current_user_can')->justReturn(true);

    $html = $this->noticeHtml();

    $this->assertStringContainsString('notice-error', $html);
    $this->assertStringContainsString('<code>wp_solu_currencies_exchange</code>, <code>wp_solu_currencies_exchange_log</code>', $html);
    $this->assertStringContainsString('action="http://localhost/wp-admin/admin-post.php"', $html);
    $this->assertStringContainsString('value="solu_currencies_exchange_create_tables"', $html);
    $this->assertStringContainsString('name="_wpnonce"', $html);
    $this->assertStringContainsString('Crear tablas ahora', $html);
  }

  public function test_sin_permisos_no_muestra_aviso(): void
  {
    $this->wpdbConTablas([]);
    Functions\when('current_user_can')->justReturn(false);

    $this->assertSame('', $this->noticeHtml());
  }

  public function test_con_tablas_no_muestra_aviso(): void
  {
    $this->wpdbConTablas(['wp_solu_currencies_exchange', 'wp_solu_currencies_exchange_log']);
    Functions\when('current_user_can')->justReturn(true);

    $this->assertSame('', $this->noticeHtml());
  }

  public function test_aviso_de_exito_tras_crear_tablas(): void
  {
    $this->wpdbConTablas(['wp_solu_currencies_exchange', 'wp_solu_currencies_exchange_log']);
    Functions\when('current_user_can')->justReturn(true);
    $_GET['solu_currencies_tables'] = 'created';

    $html = $this->noticeHtml();

    $this->assertStringContainsString('notice-success', $html);
    $this->assertStringContainsString('se crearon correctamente', $html);
  }

  public function test_aviso_si_fallo_la_creacion(): void
  {
    $this->wpdbConTablas([]);
    Functions\when('current_user_can')->justReturn(true);
    $_GET['solu_currencies_tables'] = 'error';

    $html = $this->noticeHtml();

    $this->assertStringContainsString('notice-error', $html);
    $this->assertStringContainsString('No se pudieron crear las tablas', $html);
  }

  public function test_crear_tablas_sin_permisos_corta_con_403(): void
  {
    Functions\when('current_user_can')->justReturn(false);
    Functions\expect('wp_die')->once()->andReturnUsing(function ($msg, $title, $args) {
      throw new \RuntimeException('wp_die ' . $args['response']);
    });
    Functions\expect('check_admin_referer')->never();

    $this->expectExceptionMessage('wp_die 403');
    solu_currencies_exchange_handle_create_tables();
  }

  // ---------------------------------------------------------------
  // Front: sin tablas no se consulta la BD y los precios no se rompen
  // ---------------------------------------------------------------

  public function test_save_storage_table_sin_tablas_no_consulta_la_bd(): void
  {
    $wpdb = $this->wpdbConTablas([]);
    $wpdb->shouldReceive('get_results')->never();

    $this->assertSame([], saveStorageTable());
  }

  public function test_rows_valid(): void
  {
    $local = new SoluCurrenciesExchange(currency_code: 'PEN', currency_value: '1', currency_local: '1');
    $usd   = new SoluCurrenciesExchange(currency_code: 'USD', currency_value: '3.75');

    $this->assertTrue(solu_currencies_exchange_rows_valid($local, $usd));
    $this->assertFalse(solu_currencies_exchange_rows_valid($local, null), 'Sin moneda alternativa');
    $this->assertFalse(solu_currencies_exchange_rows_valid(new SoluCurrenciesExchange(), $usd), 'Moneda local vacía');
    $this->assertFalse(solu_currencies_exchange_rows_valid($local, new SoluCurrenciesExchange()), 'Alternativa vacía');
    $this->assertFalse(
      solu_currencies_exchange_rows_valid($local, new SoluCurrenciesExchange(currency_code: 'USD', currency_value: '0')),
      'Tasa en cero'
    );
  }

  public function test_alternativa_null_si_no_esta_definida(): void
  {
    $this->assertNull(solu_currencies_exchange_get_alternative_row());
  }

  public function test_precio_de_listado_sin_monedas_devuelve_el_original(): void
  {
    // Tabla inexistente → JSON vacío → sin moneda local
    $this->wpdbConTablas([]);
    saveStorageCurrencyAlternative(new SoluCurrencyAlternative(currency_alternative_code: 'USD'));
    $product = \Mockery::mock('WC_Product');

    $this->assertSame('<span>S/ 100</span>', solu_currencies_exchange_woocommerce_price_format('<span>S/ 100</span>', $product));
  }

  public function test_precio_single_sin_moneda_alternativa_devuelve_html_de_woocommerce(): void
  {
    $this->wpdbConTablas([]);
    $product = \Mockery::mock('WC_Product');
    $product->shouldReceive('get_price_html')->once()->andReturn('<span>S/ 100</span>');

    $this->assertSame('<span>S/ 100</span>', solu_currencies_exchange_woocommerce_price_single($product));
  }
}
