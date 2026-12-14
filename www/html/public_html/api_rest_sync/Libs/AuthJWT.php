<?php


namespace Libs;

use Libs\IAuth;
use Models\UserModel;
use Libs\Solulog;
use Libs\UtilHelper;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;


class AuthJWT extends UserModel implements IAuth
{
    private $encrypt = array('HS256');


    /** Hash falso para que un usuario inexistente tarde lo mismo que uno real */
    private const DUMMY_HASH = '$2y$10$po9f1HHTFEso7ksU5nwTDOBOGDfyVPeRkaZ7aR1YjlLKKPNV5jgfO';

    public function autenticar($datos)
    {
        $ip = ClientIp::get();

        // 1. IP bloqueada: no se comprueba nada mas
        $until = LoginGuard::blockedUntil($ip);
        if ($until !== null) {
            LoginGuard::record($ip, null, 'blocked');
            return $this->blockedResponse($until);
        }

        // 2. Validar el JSON recibido (no cuenta como intento fallido)
        $datos = json_decode((string)$datos, true);
        if (!is_array($datos) || !isset($datos['user'], $datos['password'])
            || !is_string($datos['user']) || !is_string($datos['password'])
            || $datos['user'] === '' || strlen($datos['user']) > 100 || strlen($datos['password']) > 1024) {
            LoginGuard::record($ip, null, 'bad_request');
            return UtilHelper::error_400();
        }

        $user = $datos['user'];
        $password = $datos['password'];

        // 3. Buscar usuario y verificar contrasena
        $user_data = $this->userLogin($user);
        if (!$user_data) {
            password_verify($password, self::DUMMY_HASH); // mismo tiempo de respuesta
            return $this->failedResponse($ip, $user, 'unknown_user');
        }

        $needsRehash = false;
        if (!$this->verifyPassword($password, (string)$user_data->password, $needsRehash)) {
            return $this->failedResponse($ip, $user, 'wrong_password');
        }

        if ((int)$user_data->active !== 1) {
            return $this->failedResponse($ip, $user, 'inactive');
        }

        // 4. Migrar SHA1 -> password_hash en el primer login correcto
        if ($needsRehash) {
            try {
                $this->updatePasswordHash($user_data->id, password_hash($password, PASSWORD_DEFAULT));
            } catch (\Throwable $e) {
                Logger::write('error', 'No se pudo migrar el hash del usuario ' . $user_data->id);
            }
        }

        LoginGuard::success($ip, $user);

        // 5. Crear el token
        $time = time();
        $time_new = $time + (3600 * (int)__EXPIRE_TOKEN_JWT__);

        // [seguridad] Claims fijos y publicos. El secreto NUNCA va dentro del token.
        $properties = array(
            'iss' => __JWT_ISSUER__,
            'aud' => __JWT_AUDIENCE__,
            'iat' => $time,
            'nbf' => $time,
            'exp' => $time_new,
            'jti' => bin2hex(random_bytes(16)),
            'data_user' => array("id" => $user_data->id, "user" => $user_data->user, "email" => $user_data->email, "role" => $user_data->role)
        );

        $token = JWT::encode($properties, __SECRET_KEY__, 'HS256');

        $result = UtilHelper::ok();
        $result["token"] = $token;
        $result["expiration_token"] = date('Y-m-d H:i:s', $time_new);
        $result["result"] = [];
        return $result;
    }

    /**
     * Acepta hashes nuevos (password_hash) y antiguos (SHA1 de 40 caracteres).
     * $needsRehash = true si el login es correcto y el hash debe actualizarse.
     */
    private function verifyPassword(string $plain, string $hash, bool &$needsRehash): bool
    {
        if (preg_match('/^[a-f0-9]{40}$/i', $hash)) {
            $ok = hash_equals(strtolower($hash), sha1($plain));
            $needsRehash = $ok;
            return $ok;
        }
        $ok = password_verify($plain, $hash);
        $needsRehash = $ok && password_needs_rehash($hash, PASSWORD_DEFAULT);
        return $ok;
    }

    private function failedResponse(string $ip, string $user, string $reason): array
    {
        $state = LoginGuard::fail($ip, $user, $reason);
        if ($state['blocked']) {
            return $this->blockedResponse($state['blocked_until']);
        }

        // Mensaje unico: no revela si el usuario existe
        $res = UtilHelper::error_401(sprintf(
            'Usuario o contrasena incorrectos. Intentos restantes: %d de %d',
            $state['remaining'],
            LoginGuard::maxAttempts()
        ));
        $res['max_attempts'] = LoginGuard::maxAttempts();
        $res['remaining_attempts'] = $state['remaining'];
        return $res;
    }

    private function blockedResponse(string $until): array
    {
        $max = LoginGuard::maxAttempts();
        $res = UtilHelper::error_401(sprintf(
            'IP bloqueada por superar el maximo de %d intentos fallidos. Intente nuevamente despues de %s',
            $max,
            $until
        ));
        $res['error_id'] = '429';
        $res['max_attempts'] = $max;
        $res['blocked_until'] = $until;
        $res['retry_after'] = max(1, strtotime($until) - time());
        return $res;
    }


    /** @var object|null Payload del token ya validado */
    private $decodedToken = null;

    public function estaAutenticado()
    {

        if (empty($_GET['token'])) {
            return UtilHelper::error_401("No esta autenticado");
        }

        $token = $_GET['token'];

        try {
            JWT::$leeway = 30; // tolerancia de reloj en segundos
            $decoded = JWT::decode($token, new Key(__SECRET_KEY__, 'HS256'));

            // [seguridad] validar emisor y audiencia contra valores fijos
            if (($decoded->iss ?? null) !== __JWT_ISSUER__ || ($decoded->aud ?? null) !== __JWT_AUDIENCE__) {
                return UtilHelper::error_401("Token invalido");
            }
        } catch (\Firebase\JWT\ExpiredException $ex) {
            return UtilHelper::error_401("Token expirado, inicie sesion nuevamente");
        } catch (\Throwable $ex) {
            // [seguridad] no devolver el token ni detalles internos al cliente
            return UtilHelper::error_401("Token invalido");
        }

        $this->decodedToken = $decoded;
        return;
    }


    public function destruir()
    {

    }

    public function user()
    {
        $error = $this->estaAutenticado();
        if (is_array($error)) {
            return $error;
        }

        return $this->decodedToken->data_user;
    }


}
