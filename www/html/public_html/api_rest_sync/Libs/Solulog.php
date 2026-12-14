<?php

namespace Libs;

/**
 * Compatibilidad: se mantiene la misma forma de uso
 *   $log = new Solulog("error_" . date('Y') . ".log", SYSTEM_PATH . "/Logs/");
 *   $log->LogInfo($texto, 'info');
 * pero ahora escribe a traves de Logger (rotacion por tamano + enmascarado).
 *
 * "error_2026.log"   -> canal "error"   (Logs/error.log)
 * "info_2026.log"    -> canal "info"    (Logs/info.log)
 * "history_2026.log" -> canal "history" (Logs/history.log)
 * El parametro $dir_path se ignora: la carpeta la define Logger (LOG_PATH).
 */
class Solulog
{
  private $channel;

  public function __construct($filename = 'info.log', $dir_path = null)
  {
    $name = strtolower(basename((string)$filename));
    $name = preg_replace('/\.log$/', '', $name);
    $name = preg_replace('/_\d{4}(-\d{2}){0,2}$/', '', $name); // quita _2026, _2026-11...
    $this->channel = $name !== '' ? $name : 'info';
  }

  public function LogInfo($text, $label = '')
  {
    Logger::write($this->channel, sprintf(
        '[%s] [%s] ["%s" %s] [%s] [%s] %s',
        date('Y-m-d H:i:s'),
        $_SERVER['REQUEST_ID'] ?? '-',
        $_SERVER['REQUEST_METHOD'] ?? '',
        $_SERVER['REQUEST_URI'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '-',
        $label !== '' ? $label : '-',
        self::toText($text)
    ));
    return 1;
  }

  public function LogInfoSimple($text, $label = '')
  {
    Logger::write($this->channel, sprintf(
        '[%s] [%s] %s',
        date('Y-m-d H:i:s'),
        $label !== '' ? $label : '-',
        self::toText($text)
    ));
    return 1;
  }

  private static function toText($text)
  {
    if (is_array($text) || is_object($text)) {
      return json_encode(Logger::maskArray($text), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    return (string)$text;
  }
}
