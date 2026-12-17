<?php

namespace Tests\Integration;

use Config\Tables;
use Libs\AuthJWT;

class LoginTest extends DatabaseTestCase
{
	private const CLAVE = 'Clave-De-Prueba-1';

	protected function setUp(): void
	{
		parent::setUp();
		unset($_ENV['LOGIN_IP_WHITELIST'], $_ENV['TRUSTED_PROXIES']);
		$_ENV['LOGIN_MAX_ATTEMPTS'] = '3';
		$_SERVER['REMOTE_ADDR'] = '203.0.113.10';

		$this->crearUsuario('ana', password_hash(self::CLAVE, PASSWORD_DEFAULT), 1);
	}

	private function crearUsuario(string $user, string $hash, int $active): void
	{
		$this->insertar(Tables::USERS, [
			'user' => $user, 'email' => "$user@example.com", 'password' => $hash, 'role' => 'admin', 'active' => $active,
		]);
	}

	private function login(string $user, string $clave): array
	{
		return (new AuthJWT())->autenticar(json_encode(['user' => $user, 'password' => $clave]));
	}

	public function testLoginCorrectoDevuelveUnTokenValido(): void
	{
		$respuesta = $this->login('ana', self::CLAVE);
		$this->assertSame('ok', $respuesta['status']);

		$_GET['token'] = $respuesta['token'];
		$usuario = (new AuthJWT())->user();
		$_GET = [];

		$this->assertSame('ana', $usuario->user);
		$this->assertFalse(isset($usuario->password), 'El token no debe llevar la contrasena');
	}

	public function testNoRevelaSiElUsuarioExiste(): void
	{
		$existe = $this->login('ana', 'mala');
		$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
		$noExiste = $this->login('nadie', 'mala');

		$this->assertSame('401', $existe['error_id']);
		$this->assertSame($existe['error_msg'], $noExiste['error_msg']);
	}

	public function testUsuarioInactivoNoEntra(): void
	{
		$this->crearUsuario('luis', password_hash(self::CLAVE, PASSWORD_DEFAULT), 0);
		$this->assertSame('401', $this->login('luis', self::CLAVE)['error_id']);
	}

	public function testInyeccionSqlNoEntra(): void
	{
		$this->assertSame('401', $this->login("ana' OR '1'='1", 'x')['error_id']);
		$this->assertSame('401', $this->login("ana'-- ", 'x')['error_id']);
	}

	public function testPeticionIncompleta(): void
	{
		$auth = new AuthJWT();
		foreach (['', '{}', '{"user":"ana"}', '{"user":["ana"],"password":"x"}'] as $cuerpo) {
			$this->assertSame('400', $auth->autenticar($cuerpo)['error_id'], $cuerpo);
		}
	}

	public function testMigraElHashSha1EnElPrimerLogin(): void
	{
		$this->crearUsuario('eva', sha1(self::CLAVE), 1);
		$this->assertSame('ok', $this->login('eva', self::CLAVE)['status']);

		$hash = $this->valor('SELECT password FROM ' . Tables::USERS . ' WHERE user = ?', ['eva']);
		$this->assertTrue(password_verify(self::CLAVE, $hash));
		$this->assertSame('ok', $this->login('eva', self::CLAVE)['status']);
	}

	public function testBloqueaLaIpAlLlegarAlMaximo(): void
	{
		$this->assertSame('401', $this->login('ana', 'mala')['error_id']);
		$this->assertSame('401', $this->login('ana', 'mala')['error_id']);
		$this->assertSame('429', $this->login('ana', 'mala')['error_id']);
		$this->assertSame('429', $this->login('ana', self::CLAVE)['error_id'], 'Bloqueada aunque la clave sea correcta');

		$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
		$this->assertSame('ok', $this->login('ana', self::CLAVE)['status'], 'Otra IP no se ve afectada');
	}

	public function testUnLoginCorrectoReiniciaElConteo(): void
	{
		$this->login('ana', 'mala');
		$this->login('ana', 'mala');
		$this->login('ana', self::CLAVE);

		$this->assertSame(2, $this->login('ana', 'mala')['remaining_attempts']);
	}

	public function testElBloqueoTermina(): void
	{
		$this->insertar(Tables::IP_BLOCKS, [
			'ip' => '203.0.113.10',
			'blocked_until' => date('Y-m-d H:i:s', time() - 60),
			'failed_count' => 3,
			'created_at' => date('Y-m-d H:i:s', time() - 90000),
		]);

		$this->assertSame('ok', $this->login('ana', self::CLAVE)['status']);
	}

	public function testLaListaBlancaNoSeBloquea(): void
	{
		$_ENV['LOGIN_IP_WHITELIST'] = '192.168.1.50,203.0.113.10';
		for ($i = 0; $i < 5; $i++) {
			$this->assertSame('401', $this->login('ana', 'mala')['error_id']);
		}
		$this->assertSame('ok', $this->login('ana', self::CLAVE)['status']);
	}
}
