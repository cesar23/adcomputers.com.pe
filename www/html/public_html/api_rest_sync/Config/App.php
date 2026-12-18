<?php

namespace Config;

/**
 * Valores fijos de la API. Uso:  App::VERSION
 *
 * Aqui NO van claves ni contrasenas: esas van en el .env.
 * Los limites son valores por defecto: si el .env define una variable
 * con el mismo nombre (por ejemplo LOGIN_MAX_ATTEMPTS=10), manda el .env.
 */
final class App
{
    public const VERSION = '3.3.2';

    // Proteccion del login (Libs/LoginGuard.php)
    public const LOGIN_MAX_ATTEMPTS     = 5;
    public const LOGIN_WINDOW_MINUTES   = 15;
    public const LOGIN_BLOCK_HOURS      = 24;
    public const LOGIN_CLEANUP_PERCENT  = 2;
    public const LOGIN_HISTORY_DAYS     = 30;
    public const LOGIN_HISTORY_MAX_ROWS = 200000;

    // Rango aceptado para el tipo de cambio
    public const TIPO_CAMBIO_MIN = 1;
    public const TIPO_CAMBIO_MAX = 10;
}
