<?php

namespace Models;

use Config\Database;
use Config\Tables;
use \PDO;
use Exception;

/**
 * Tipo de cambio para pcbyte.com.pe con el plugin WOOCS.
 * La configuracion de monedas esta serializada en wp_options (option_name = 'woocs').
 */
class OptionPcbyteModel extends Database
{
    // Tables
    private $db_table = Tables::WP_OPTIONS;

    // Moneda (clave dentro de woocs) cuyo rate se actualiza
    private $currency_key = "PER";

    private $DB;

    public function __construct()
    {
    }

    function getConnection()
    {
        return $this->DB = Database::connect();
    }

    /**
     * Lee woocs, cambia solo el rate de PER y lo guarda.
     * El resto de monedas y ajustes del plugin se conservan tal cual.
     *
     * @param float $tipoCambioSoles
     * @return array
     * @throws Exception
     */
    public function updateOptionTipoCambioPcbyteModel($tipoCambioSoles)
    {
        $tipoCambioSoles = floatval($tipoCambioSoles);

        try {
            $db = $this->getConnection();

            // 1. Leer la configuracion actual
            $stmt = $db->prepare("SELECT option_value FROM {$this->db_table} WHERE option_name = 'woocs' LIMIT 1");
            $stmt->execute();
            $raw = $stmt->fetchColumn();

            if ($raw === false) {
                return $this->respuesta(true, 0, "No existe la opcion 'woocs' en {$this->db_table}");
            }

            $currencies = @unserialize($raw, ['allowed_classes' => false]);
            if (!is_array($currencies)) {
                return $this->respuesta(true, 0, "La opcion 'woocs' no tiene un formato valido");
            }

            if (!isset($currencies[$this->currency_key]) || !is_array($currencies[$this->currency_key])) {
                return $this->respuesta(true, 0, "La moneda {$this->currency_key} no esta configurada en WOOCS");
            }

            $rateAnterior = isset($currencies[$this->currency_key]['rate'])
                ? floatval($currencies[$this->currency_key]['rate'])
                : null;

            // 2. Mismo valor: no es un error, no hace falta escribir
            if ($rateAnterior !== null && abs($rateAnterior - $tipoCambioSoles) < 0.000001) {
                return $this->respuesta(false, 0, "", [
                    "currency" => $this->currency_key,
                    "rate_anterior" => $rateAnterior,
                    "rate_nuevo" => $tipoCambioSoles,
                    "sin_cambios" => true,
                ]);
            }

            // 3. Cambiar solo el rate y guardar
            $currencies[$this->currency_key]['rate'] = $tipoCambioSoles;

            $sql = "UPDATE {$this->db_table} SET option_value = ? WHERE option_name = 'woocs'";
            $stmt = $db->prepare($sql);
            $stmt->execute([serialize($currencies)]);

            // rowCount 0 aqui no es error: MySQL devuelve 0 si el valor guardado es identico
            return $this->respuesta(false, $stmt->rowCount(), "", [
                "currency" => $this->currency_key,
                "rate_anterior" => $rateAnterior,
                "rate_nuevo" => $tipoCambioSoles,
                "sin_cambios" => false,
            ]);
        } catch (\PDOException $ex) {
            throw new Exception($ex->getMessage(), 0, $ex);
        }
    }

    private function respuesta($error, $rowAffect, $msg, $row = null)
    {
        return array(
            "rowCount" => $rowAffect,
            "rowAffect" => $rowAffect,
            "error" => $error,
            "msg_error" => $msg,
            "rows" => $row ? [$row] : []
        );
    }
}
