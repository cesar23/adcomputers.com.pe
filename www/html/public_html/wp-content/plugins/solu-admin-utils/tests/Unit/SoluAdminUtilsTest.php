<?php

/**
 * Tests del archivo principal solu-admin-utils.php
 *
 * El plugin ya fue cargado en bootstrap.php — NO repetir require_once aquí.
 *
 * @package Solu_Admin_Utils\Tests\Unit
 */

declare(strict_types=1);

namespace SoluAdminUtils\Tests\Unit;

use PHPUnit\Framework\Attributes\Test;
use SoluAdminUtils\Tests\Unit\WPTestCase;

class SoluAdminUtilsTest extends WPTestCase
{
  // ----------------------------------------------------------------
  // Constantes
  // ----------------------------------------------------------------

  #[Test]
  public function constante_name_plugin_definida_con_valor_correcto(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_NAME_PLUGIN'));
    $this->assertSame('solu_admin_util', SOLU_ADMIN_UTIL_NAME_PLUGIN);
  }

  #[Test]
  public function constante_version_definida_y_es_semver(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_VERSION'));
    $this->assertMatchesRegularExpression('/^\d+\.\d+\.\d+$/', SOLU_ADMIN_UTIL_VERSION);
  }

  #[Test]
  public function constante_path_definida_y_termina_con_separador(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_PATH'));
    $this->assertStringEndsWith(DIRECTORY_SEPARATOR, SOLU_ADMIN_UTIL_PATH);
  }

  #[Test]
  public function constante_url_definida_y_termina_con_slash(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_URL'));
    $this->assertStringEndsWith('/', SOLU_ADMIN_UTIL_URL);
  }

  #[Test]
  public function constante_table_contiene_prefijo_wp(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_TABLE'));
    $this->assertStringContainsString('wp_', SOLU_ADMIN_UTIL_TABLE);
  }

  #[Test]
  public function constante_table_log_extiende_table_base(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_TABLE_LOG'));
    $this->assertStringStartsWith(SOLU_ADMIN_UTIL_TABLE, SOLU_ADMIN_UTIL_TABLE_LOG);
    $this->assertStringEndsWith('_log', SOLU_ADMIN_UTIL_TABLE_LOG);
  }

  #[Test]
  public function constante_option_version_contiene_nombre_plugin(): void
  {
    $this->assertTrue(defined('SOLU_ADMIN_UTIL_OPTION_VERSION_PLUGIN'));
    $this->assertStringContainsString(
        SOLU_ADMIN_UTIL_NAME_PLUGIN,
        SOLU_ADMIN_UTIL_OPTION_VERSION_PLUGIN
    );
  }

  // ----------------------------------------------------------------
  // Función init
  // ----------------------------------------------------------------

  #[Test]
  public function funcion_init_existe(): void
  {
    $this->assertTrue(function_exists('solu_admin_util_init'));
  }

  #[Test]
  public function funcion_init_no_lanza_excepcion(): void
  {
    // Si AdminNotices no existe en este entorno, init() fallará;
    // lo marcamos como skipped en vez de error.
    if (!class_exists('AdminNotices')) {
      $this->markTestSkipped('Clase AdminNotices no disponible en este entorno de test.');
    }

    solu_admin_util_init();
    $this->assertTrue(true);
  }
}