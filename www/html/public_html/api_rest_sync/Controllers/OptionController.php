<?php

namespace Controllers;

use Config\App;
use Libs\UtilHelper;
use Models\OptionModel;
use Libs\Solulog;
use Libs\AuthJWT;

class OptionController extends OptionModel
{
    private $dataJSON = [];

    private $_auth;

    function __construct()
    {
        header("Access-Control-Allow-Origin: *");
        header("Content-Type: application/json; charset=UTF-8");

        // [seguridad] Autenticar ANTES de cargar WordPress: sin token valido no se ejecuta nada
        $this->_auth = new AuthJWT();
        $this->_auth();

        // Llamar al constructor del padre para inicializar wpPlugin
        parent::__construct();
    }

    /**
     * [seguridad] Verifica el token. error_401() pone 'status' => 'error' en el nivel
     * superior del array (no dentro de 'result'), por eso se comprueba 'status'.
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

    function test()
    {
        $postBody = file_get_contents("php://input");
        $datosArray = UtilHelper::ok();
        $this->dataJSON["data"] = $postBody;
        http_response_code(200);
        echo json_encode($datosArray);
        exit();
    }


    function updateOptionTipoCambioV2()
    {
        // [seguridad] la autenticacion ya se hizo en el constructor
        $postBody = file_get_contents("php://input");

        try {


            $data = json_decode($postBody);
            if (!is_object($data) || !isset($data->tipo_cambio, $data->currency_code)) {
                $this->responderError400("Debe enviar tipo_cambio y currency_code");
            }
            $tipoCambio = $this->validarTipoCambio($data->tipo_cambio);
            // Codigo ISO 4217: tres letras mayusculas (USD, PEN, EUR...)
            if (!is_string($data->currency_code) || !preg_match('/^[A-Z]{3}$/', $data->currency_code)) {
                $this->responderError400("currency_code debe ser un codigo de 3 letras, por ejemplo PEN");
            }

            $datosArray = UtilHelper::ok();
            $res=$this->updateOptionTipoCambioV2Model($tipoCambio, $data->currency_code);
            $datosArray["result"][]=$res;
            http_response_code(200);
            echo json_encode($datosArray);
        } catch (\Exception $e) {

            http_response_code(500);
            echo json_encode(UtilHelper::error_500("No se pudo actualizar el tipo de cambio"));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'error');
        }


        exit();
    }

}
