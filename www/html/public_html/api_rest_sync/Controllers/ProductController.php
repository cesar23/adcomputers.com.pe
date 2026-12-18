<?php

namespace Controllers;

use Libs\UtilHelper;
use PDO;
use Models\ProductModel;
use Libs\Solulog;
use Libs\AuthJWT;
use Libs\InputFilter;

class ProductController extends ProductModel
{
    private $dataJSON = [];

    private $_auth;

    function __construct()
    {
        $this->_auth = new AuthJWT();
        header("Access-Control-Allow-Origin: *");
        header("Content-Type: application/json; charset=UTF-8");
    }

    function _auth(){
        //-Validacio por token
        $datosArray = $this->_auth->estaAutenticado();
        //Si  hay  un error mostramos
        if (isset($datosArray['status']) && $datosArray['status'] == 'error') {
            http_response_code(401);
            echo json_encode($datosArray);
            exit();
        }
    }

    /** Respuesta 400 cuando el cuerpo de la peticion no es valido */
    private function datosInvalidos($msg)
    {
        http_response_code(400);
        $res = UtilHelper::error_400();
        $res['error_msg'] = $msg;
        echo json_encode($res);
        exit();
    }

    /** Resultado de un elemento rechazado: mismo formato que devuelve ProductModel */
    private function itemInvalido($item, $msg)
    {
        return array(
            "rowCount" => 0,
            "rowAffect" => 0,
            "post_id" => is_object($item) ? ($item->post_id ?? null) : null,
            "cod_prod" => is_object($item) ? ($item->cod_prod ?? null) : null,
            "error" => true,
            "msg_error" => $msg,
            "rows" => []
        );
    }

    function test()
    {
//        $postBody = file_get_contents("php://input");
        $postBody=array("fff"=>"fff");
        $datosArray = UtilHelper::ok();
        $datosArray["data"]=($postBody);
        $this->dataJSON["data"] = $postBody;
        http_response_code(200);
        echo json_encode($datosArray,true);
        exit();
    }

    function test_ids()
    {

        $datosArray = UtilHelper::ok();
        $postBody = file_get_contents("php://input");
        $data = json_decode($postBody);
        if (count($data) > 0) {
            foreach ($data as $item) {
                //getProductMeta($post_id)
            }
        }


        $this->dataJSON["data"] = $postBody;
        http_response_code(200);
        echo json_encode($datosArray);
        exit();
    }


    function getProductsIDSoftLink()
    {
        $this->_auth();


        try {


            $stmt = $this->getProductsIDSoftLinkModel();
            $itemCount = $stmt->rowCount();

            $datosArray = UtilHelper::ok();

            //echo json_encode($itemCount);

            if ($itemCount > 0) {


//                $datosArray["result"]['items']= array();
                $datosArray['rowCount'] = $itemCount;
                while ($row = $stmt->fetch(PDO::FETCH_OBJ)) {
                    $datosArray["result"][]=array(
                        "post_id" => $row->post_id,
                        "sku" => $row->meta_value

                    );
                }
                http_response_code(200);
                echo json_encode($datosArray);
            } else {
                http_response_code(200);
                $datosArray['rowCount'] = 0;
                echo json_encode($datosArray);
            }
        } catch (\Exception $e) {

            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'info');
        }


        exit();
    }

    function updateProductStock()
    {
        //-Validacio por token
        $this->_auth();
        $postBody = file_get_contents("php://input");


        try {

            $data = InputFilter::jsonList($postBody);
            //----- start data base response
            $datosArray = UtilHelper::ok();

            if (count($data) > 0){
                foreach ($data as $item) {
                    // Un elemento con datos malos no detiene a los demas
                    try {
                        $stock_act = InputFilter::quantity(InputFilter::field($item, 'stock_act'), 'stock_act');
                        $cod_prod = InputFilter::code(InputFilter::field($item, 'cod_prod'), 'cod_prod');
                        $post_id = InputFilter::id(InputFilter::field($item, 'post_id'), 'post_id');
                    } catch (\InvalidArgumentException $e) {
                        $datosArray["result"][]=$this->itemInvalido($item, $e->getMessage());
                        continue;
                    }

                    $res=$this->updateProductStockModel(
                            $stock_act,
                            $cod_prod,
                            $post_id);
                    $datosArray["result"][]=$res;

                }
            }

            //----- end data base response
            http_response_code(200);
            echo json_encode($datosArray);
        } catch (\InvalidArgumentException $e) {
            $this->datosInvalidos($e->getMessage());
        } catch (\Exception $e) {

            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'info');
        }


        exit();
    }

    function updateProductPrice()
    {
        //-Validacio por token
        $this->_auth();

        $postBody = file_get_contents("php://input");


        try {

            $data = InputFilter::jsonList($postBody);
            //----- start data base response
            $datosArray = UtilHelper::ok();

            if (count($data) > 0){
                foreach ($data as $item) {
                    // Un elemento con datos malos no detiene a los demas
                    try {
                        $precio_venta = InputFilter::price(InputFilter::field($item, 'precio_venta'), 'precio_venta');
                        $cod_prod = InputFilter::code(InputFilter::field($item, 'cod_prod'), 'cod_prod');
                        $post_id = InputFilter::id(InputFilter::field($item, 'post_id'), 'post_id');
                    } catch (\InvalidArgumentException $e) {
                        $datosArray["result"][]=$this->itemInvalido($item, $e->getMessage());
                        continue;
                    }

                    $res=$this->updateProductPrecioModel(
                            $precio_venta,
                            $cod_prod,
                            $post_id);
                    $datosArray["result"][]=$res;

                }
            }

            //----- end data base response
            http_response_code(200);
            echo json_encode($datosArray);
        } catch (\InvalidArgumentException $e) {
            $this->datosInvalidos($e->getMessage());
        } catch (\Exception $e) {

            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'info');
        }


        exit();
    }


    function updateProductStock_ant()
    {
        //-Validacio por token
        $datosArray = $this->_auth->estaAutenticado();
        //Si  hay  un error mostramos
        if (isset($datosArray["result"]["error_id"])) {
            $responseCode = $datosArray["result"]["error_id"];
            http_response_code($responseCode);
            echo json_encode($datosArray);
            exit();
        }

        $postBody = file_get_contents("php://input");

        try {

            $regUpdate=0;


            $data = json_decode($postBody);
            $datosArray = UtilHelper::ok();
            $datosArray["data"]=[];
            $product_update=0;
            $stock_update=0;
            $precio_update=0;

            //        /Aqui es  donde  actualizamos el stock en la  web
            if (count($data) > 0)
                foreach ($data as $item) {
                    //                $informacion="post_id:{$item->post_id},cod_prod:{$item->cod_prod},stock_act_sys:{$item->stock_act_sys}";




                    if($item->type==="product"){
                      $res=$this->updateProductNombreModel(
                            $item->nom_prod,
                            $item->post_id);
                        $item->querysql=$res;

                        $datosArray["data"][]=$item;
                        $regUpdate++;
                    }

                    if($item->type==="stock"){



                        $res=$this->updateProductStockModel(
                            $item->stock_act,
                            $item->post_id);

                        $item->querysql=$res;
                        $datosArray["data"][]=$item;
                        $regUpdate++;
                    }

                    if($item->type==="precio"){
                        $res=$this->updateProductPrecioModel(
                            $item->precio_venta,
                            $item->post_id);
                        $item->querysql=$res;
                        $datosArray["data"][]=$item;
                        $regUpdate++;

                    }



                }

            $datosArray["updateCount"]=$regUpdate;
            http_response_code(200);
            echo json_encode($datosArray);
        } catch (\Exception $e) {

            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'info');
        }


        exit();
    }


  //-------------Nuevas Funcioens
    function updateProductV2()
    {
        //-Validacio por token
        $this->_auth();

        $postBody = file_get_contents("php://input");
//        $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
//        $log->LogInfo($postBody, 'info');

        try {

            $data = InputFilter::jsonObject($postBody);
            $nom_prod = InputFilter::text(InputFilter::field($data, 'nom_prod'), 'nom_prod');
            $post_id = InputFilter::id(InputFilter::field($data, 'post_id'), 'post_id');
            // cod_prod es opcional en esta ruta: solo se usa en la respuesta y el historial
            $cod_prod = isset($data->cod_prod) ? InputFilter::code($data->cod_prod, 'cod_prod') : '';

            $res=$this->updateProductNombreModel(
                $nom_prod,
                $cod_prod,
                $post_id);

            //----- start data base response
            $datosArray = UtilHelper::ok();

            $datosArray["result"]=$res;
            //----- end data base response
            http_response_code(200);
            echo json_encode($datosArray);
            exit();
        } catch (\InvalidArgumentException $e) {
            $this->datosInvalidos($e->getMessage());
        } catch (\Exception $e) {

            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'info');
        }


        exit();
    }

    function updateProductV3()
    {
        //-Validacio por token
        $this->_auth();

        $postBody = file_get_contents("php://input");

        try {

            $regUpdate=0;


            $data = InputFilter::jsonList($postBody);
            //----- start data base response
            $datosArray = UtilHelper::ok();

            if (count($data) > 0){
                foreach ($data as $item) {
                    // Un elemento con datos malos no detiene a los demas
                    try {
                        $nom_prod = InputFilter::text(InputFilter::field($item, 'nom_prod'), 'nom_prod');
                        $cod_prod = InputFilter::code(InputFilter::field($item, 'cod_prod'), 'cod_prod');
                        $post_id = InputFilter::id(InputFilter::field($item, 'post_id'), 'post_id');
                    } catch (\InvalidArgumentException $e) {
                        $datosArray["result"][]=$this->itemInvalido($item, $e->getMessage());
                        continue;
                    }

                    $res=$this->updateProductNombreModel(
                            $nom_prod,
                            $cod_prod,
                            $post_id);
                    $datosArray["result"][]=$res;

                }
            }

            //----- end data base response
            http_response_code(200);
            echo json_encode($datosArray);
        } catch (\InvalidArgumentException $e) {
            $this->datosInvalidos($e->getMessage());
        } catch (\Exception $e) {
            http_response_code(404);
            echo json_encode(array("status" => 'error', "message" => $e->getMessage()));

            $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
            $log->LogInfo($e->getMessage(), 'error');
        }


        exit();
    }
}
