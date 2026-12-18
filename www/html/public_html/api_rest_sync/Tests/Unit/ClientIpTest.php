<?php

namespace Tests\Unit;

use Libs\ClientIp;
use PHPUnit\Framework\TestCase;

class ClientIpTest extends TestCase
{
    private $env;
    private $server;

    protected function setUp(): void
    {
        $this->env = $_ENV;
        $this->server = $_SERVER;
    }

    protected function tearDown(): void
    {
        $_ENV = $this->env;
        $_SERVER = $this->server;
    }

    public function testListaConVariasIps(): void
    {
        $_ENV['IP_BLACKLIST'] = '203.0.113.10, 198.51.100.7';

        $this->assertTrue(ClientIp::isBlacklisted('203.0.113.10'));
        $this->assertTrue(ClientIp::isBlacklisted('198.51.100.7'));
        $this->assertFalse(ClientIp::isBlacklisted('203.0.113.11'));
    }

    public function testSinListaNegraNoSeBloqueaANadie(): void
    {
        unset($_ENV['IP_BLACKLIST']);
        $this->assertFalse(ClientIp::isBlacklisted('203.0.113.10'));

        $_ENV['IP_BLACKLIST'] = '';
        $this->assertFalse(ClientIp::isBlacklisted('203.0.113.10'));
    }

    public function testRangos(): void
    {
        $this->assertTrue(ClientIp::inList('198.51.100.255', ['198.51.100.0/24']));
        $this->assertFalse(ClientIp::inList('198.51.101.1', ['198.51.100.0/24']));
        $this->assertTrue(ClientIp::inList('10.0.0.129', ['10.0.0.128/25']));
        $this->assertFalse(ClientIp::inList('10.0.0.127', ['10.0.0.128/25']));
        $this->assertTrue(ClientIp::inList('2001:db8::5', ['2001:db8::/32']));
    }

    public function testLaListaBlancaGanaALaNegra(): void
    {
        $_ENV['IP_BLACKLIST'] = '192.168.1.0/24';
        $_ENV['LOGIN_IP_WHITELIST'] = '192.168.1.50';

        $this->assertFalse(ClientIp::isBlacklisted('192.168.1.50'));
        $this->assertTrue(ClientIp::isBlacklisted('192.168.1.51'));
    }

    public function testUnRangoMalEscritoNoCoincideConTodas(): void
    {
        foreach (['203.0.113.1/', '203.0.113.1/99', '203.0.113.1/abc', 'abc'] as $rango) {
            $this->assertFalse(ClientIp::inList('8.8.8.8', [$rango]), $rango);
        }
    }

    public function testIgnoraXForwardedForSiNoVieneDeUnProxyDeConfianza(): void
    {
        unset($_ENV['TRUSTED_PROXIES']);
        $_SERVER['REMOTE_ADDR'] = '203.0.113.10';
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '192.168.1.50';

        $this->assertSame('203.0.113.10', ClientIp::get());
    }

    public function testUsaXForwardedForDetrasDeUnProxyDeConfianza(): void
    {
        $_ENV['TRUSTED_PROXIES'] = '10.0.0.1';
        $_SERVER['REMOTE_ADDR'] = '10.0.0.1';
        // La primera IP la pudo inventar el cliente; vale la ultima que no es un proxy
        $_SERVER['HTTP_X_FORWARDED_FOR'] = '1.1.1.1, 203.0.113.10';

        $this->assertSame('203.0.113.10', ClientIp::get());
    }
}
