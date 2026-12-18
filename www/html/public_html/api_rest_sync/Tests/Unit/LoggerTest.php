<?php

namespace Tests\Unit;

use Libs\Logger;
use PHPUnit\Framework\TestCase;

class LoggerTest extends TestCase
{
    public function testOcultaContrasenasEnJson(): void
    {
        $texto = Logger::maskString('{"user":"ana","password":"Secreta1"}');

        $this->assertStringNotContainsString('Secreta1', $texto);
        $this->assertStringContainsString('ana', $texto);
    }

    public function testOcultaClavesEnTextoYEnUrls(): void
    {
        $this->assertStringNotContainsString('Secreta1', Logger::maskString('Body: {"password":"Secreta1"}'));
        $this->assertStringNotContainsString('abc123', Logger::maskString('GET /product?token=abc123&x=1'));
        $this->assertStringNotContainsString('abc.def', Logger::maskString('Authorization: Bearer abc.def'));
    }

    public function testOcultaClavesAnidadas(): void
    {
        $datos = Logger::maskArray(['a' => ['Password' => 'Secreta1', 'id' => 5]]);

        $this->assertNotSame('Secreta1', $datos['a']['Password']);
        $this->assertSame(5, $datos['a']['id']);
    }
}
