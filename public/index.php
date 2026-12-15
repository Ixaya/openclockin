<?php

declare(strict_types=1);

/**
 * Único punto de entrada HTTP de OpenClockIn.
 *
 * El documento raíz del servidor web es `public/`: `src/`, `db/` y `vendor/` quedan fuera
 * del alcance del navegador, así que ninguna ruta adivinada sirve un fichero de código.
 *
 * Este fichero no tiene lógica: arma la petición desde el entorno, deja que `App` decida
 * y escribe la respuesta. Todo lo demás se puede probar sin servidor web.
 *
 * Uso en desarrollo:
 *   php -S 127.0.0.1:8080 -t public public/index.php
 */

use OpenClockIn\Db;
use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;

$autoload = dirname(__DIR__) . '/vendor/autoload.php';
if (! is_file($autoload)) {
    http_response_code(500);
    echo 'Falta vendor/autoload.php: ejecuta "composer install".';
    exit;
}
require $autoload;

// Un error de PHP nunca se pinta en la pantalla: puede llevar datos de una persona.
ini_set('display_errors', '0');
error_reporting(E_ALL);

(new App(Db::fromEnv()))->handle(Request::fromGlobals())->send();
