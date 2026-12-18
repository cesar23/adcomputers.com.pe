<?php


namespace Libs;


class UtilHelper
{
    public static   $response = [
        'status' => "ok",
        "result" => array()
    ];

    public static  function ok(){
        self::$response['status'] = "ok";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['result'] = [];
        return self::$response;
    }

    public static  function error_405(){
        self::$response['status'] = "error";
        self::$response['error_id'] = "405";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_msg'] = "Metodo no permitido";
        self::$response['result'] = array(
        );
        return self::$response;
    }

    public static function error_200($valor = "Datos incorrectos"){
        self::$response['status'] = "error";
        self::$response['error_id'] = "200";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_msg'] = $valor;
        self::$response['result'] = array(
        );

        return self::$response;
    }


    public static function error_400(){
        self::$response['status'] = "error";
        self::$response['error_id'] = "400";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_msg'] = "Datos enviados incompletos o con formato incorrecto";
        self::$response['result'] = array(
        );
        return self::$response;
    }


    public static function error_500($valor = "Error interno del servidor"){
        self::$response['status'] = "error";
        self::$response['error_id'] = "500";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_msg'] = $valor;
        self::$response['result'] = array(
        );
        return self::$response;
    }


    public static function error_401($valor = "No autorizado"){
        self::$response['status'] = "error";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_id'] = "401";
        self::$response['error_msg'] = $valor;
        self::$response['result'] = array(
        );

        return self::$response;
    }

    public static function error_403($valor = "Acceso denegado"){
        self::$response['status'] = "error";
        self::$response['application_date'] = date('Y-m-d H:i:s');
        self::$response['error_id'] = "403";
        self::$response['error_msg'] = $valor;
        self::$response['result'] = array(
        );

        return self::$response;
    }

    public static function encriptar($string){
        return md5($string);
    }

    /**
     * [seguridad] Antes concatenaba __SECRET_KEY__ y se enviaba dentro del JWT.
     * Ahora devuelve solo la audiencia publica. No usar como secreto.
     */
    public static function  tokenPorCliente() {
        return __JWT_AUDIENCE__;
    }

    public static function tokenGenerate($extra='') {
        $extra=str_pad($extra, 10, "0", STR_PAD_LEFT);
        return (UtilHelper::tokenPorCliente() . $extra);
    }

}
