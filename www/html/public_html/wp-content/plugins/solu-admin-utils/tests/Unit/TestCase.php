<?php

declare(strict_types=1);

namespace SoluAdminUtils\Tests\Unit;

use Brain\Monkey;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use PHPUnit\Framework\TestCase;

abstract class WPTestCase extends TestCase
{
  use MockeryPHPUnitIntegration;

  protected function setUp(): void
  {
    parent::setUp();
    Monkey\setUp();

    // Stubs por defecto reutilizables en todos los tests.
    // Los tests que necesiten expectativas específicas usan
    // Monkey\Functions\expect() encima de estos stubs.
    Monkey\Functions\stubs([
        'add_action'                 => true,
        'add_filter'                 => true,
        'do_action'                  => null,
        'register_activation_hook'   => true,
        'register_deactivation_hook' => true,
        'update_option'              => true,
        'delete_option'              => true,
        'get_option'                 => [],           // array vacío → in_array() no falla
        'is_admin'                   => false,
        'wp_enqueue_style'           => null,
        'wp_enqueue_script'          => null,
        'wp_kses_post'               => fn($t) => $t,
        'admin_url'                  => fn($p = '') => 'http://localhost/wp-admin/' . ltrim($p, '/'),
        'get_bloginfo'               => fn() => '6.5',
        'esc_attr'                   => fn($t) => $t,
        'esc_url'                    => fn($t) => $t,
        '__'                         => fn($t) => $t,
        'esc_html__'                 => fn($t) => $t,
        'esc_html'                   => fn($t) => $t,
        'apply_filters'              => fn($tag, $val) => $val,
    ]);
  }

  protected function tearDown(): void
  {
    Monkey\tearDown();
    parent::tearDown();
  }
}