<?php

namespace Controllers;

use Config\App;
use Libs\UtilHelper;
use Libs\Solulog;
use Libs\AuthJWT;
use Models\OptionPcbyteModel;

/**
 * Controlador del tipo de cambio para pcbyte.com.pe (plugin WOOCS).
 *
 * NO extiende OptionModel, asi que no carga WordPress ni exige el plugin
 * Solu Currencies Exchange. Escribe directo en wp_options (option_name = 'woocs')
 * a traves de OptionPcbyteModel.
 */
class OptionWebController
{
    private $_auth;

    function __construct()
    {
        header("Access-Control-Allow-Origin: *");
        header("Content-Type: application/json; charset=UTF-8");

        // [seguridad] Autenticar antes de hacer nada
        $this->_auth = new AuthJWT();
        $this->_auth();
    }

    /**
     * [seguridad] Verifica el token. error_401() pone 'status' => 'error' en el nivel superior.
     */
    private function _auth()
    {
        $datosArray = $this->_auth->estaAutenticado();
        if (isset($datosArray['status']) && $datosArray['status'] === 'error') {
            http_response_code(401);
            echo json_encode($datosArray);
            exit();
        }
    }

    /**
     * [seguridad] Valida el tipo de cambio: numerico y dentro de un rango razonable.
     * Ajusta TIPO_CAMBIO_MIN / TIPO_CAMBIO_MAX en .env si lo necesitas.
     */
    private function validarTipoCambio($valor)
    {
        $min = (float)($_ENV['TIPO_CAMBIO_MIN'] ?? App::TIPO_CAMBIO_MIN);
        $max = (float)($_ENV['TIPO_CAMBIO_MAX'] ?? App::TIPO_CAMBIO_MAX);
        $tc = filter_var($valor, FILTER_VALIDATE_FLOAT);
        if ($tc === false || $tc < $min || $tc > $max) {
            $this->responderError400("tipo_cambio debe ser un numero entre $min y $max");
        }
        return $tc;
    }

    private function responderError400($msg)
    {
        http_response_code(400);
        $res = UtilHelper::error_400();
        $res['error_msg'] = $msg;
        echo json_encode($res);
        exit();
    }

    /**
     * POST /option/up-tipo-cambio-web
     * Body: {"tipo_cambio": 3.75}
     */
    function updateOptionTipoCambio()
    {
        $postBody = file_get_contents("php://input");

        $data = json_decode($postBody);
        if (!is_object($data) || !isset($data->tipo_cambio)) {
            $this->responderError400("Debe enviar tipo_cambio");
        }
        $tipoCambio = $this->validarTipoCambio($data->tipo_cambio);

        try {
            $model = new OptionPcbyteModel();
            $res = $model->updateOptionTipoCambioPcbyteModel($tipoCambio);

            if (!empty($res['error'])) {
                http_response_code(500);
                $datosArray = UtilHelper::error_500($res['msg_error']);
            } else {
                http_response_code(200);
                $datosArray = UtilHelper::ok();
            }
            $datosArray["result"][] = $res;
            echo json_encode($datosArray);
        } catch (\Throwable $e) {
            http_response_code(500);
            echo json_encode(UtilHelper::error_500("No se pudo actualizar el tipo de cambio"));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'error');
        }

        exit();
    }
}
