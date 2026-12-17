<?php

namespace Tests\Unit;

use Firebase\JWT\JWT;
use Libs\AuthJWT;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

/** Validacion del token que llega en ?token= */
class AuthTokenTest extends TestCase
{
    private $auth;

    protected function setUp(): void
    {
        // Sin constructor: el constructor abre la base de datos y aqui no hace falta
        $this->auth = (new ReflectionClass(AuthJWT::class))->newInstanceWithoutConstructor();
        $_GET = [];
    }

    protected function tearDown(): void
    {
        $_GET = [];
    }

    private function token(array $cambios = [], string $clave = __SECRET_KEY__): string
    {
        return JWT::encode($cambios + [
            'iss' => __JWT_ISSUER__,
            'aud' => __JWT_AUDIENCE__,
            'iat' => time(),
            'exp' => time() + 3600,
            'data_user' => ['id' => 1, 'user' => 'ana'],
        ], $clave, 'HS256');
    }

    private function assertRechazado(?string $token): void
    {
        $_GET = $token === null ? [] : ['token' => $token];
        $respuesta = $this->auth->user();

        $this->assertIsArray($respuesta);
        $this->assertSame('error', $respuesta['status']);
        $this->assertSame('401', $respuesta['error_id']);
    }

    public function testTokenValido(): void
    {
        $_GET['token'] = $this->token();
        $this->assertSame('ana', $this->auth->user()->user);
    }

    public function testSinToken(): void
    {
        $this->assertRechazado(null);
    }

    public function testTokenExpirado(): void
    {
        $this->assertRechazado($this->token(['exp' => time() - 3600]));
    }

    public function testTokenFirmadoConOtraClave(): void
    {
        $this->assertRechazado($this->token([], 'otra-clave-distinta-0123456789abcdefgh'));
    }

    public function testTokenDeOtroEmisorOAudiencia(): void
    {
        $this->assertRechazado($this->token(['iss' => 'otro']));
        $this->assertRechazado($this->token(['aud' => 'otro']));
    }

    public function testTokenSinFirma(): void
    {
        $partes = explode('.', $this->token());
        $cabecera = JWT::urlsafeB64Encode('{"typ":"JWT","alg":"none"}');

        $this->assertRechazado($cabecera . '.' . $partes[1] . '.');
        $this->assertRechazado('basura');
    }
}
