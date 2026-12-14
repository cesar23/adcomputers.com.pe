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
  }

  protected function tearDown(): void
  {
    Monkey\tearDown();
    parent::tearDown();
  }
}