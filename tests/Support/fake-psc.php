<?php

declare(strict_types=1);

/*
 * PSC falso para pruebas: un servidor HTTP mínimo que habla RFC 3161.
 *
 * Lo levanta `tests/HttpTransportTest.php` con `php -S` y obedece a dos variables de
 * entorno: dónde está la TSA local que firma (`FAKE_PSC_TSA_DIR`) y qué modo toca
 * (`FAKE_PSC_MODE_FILE`, un fichero que la prueba reescribe entre peticiones).
 *
 * Existe para poder probar el camino real de red —código 200, tipo de contenido, DER de
 * ida y vuelta— sin contratar un PSC, y para reproducir las formas en las que un PSC *no*
 * contesta: proxy que sirve HTML, 400, 500, cuerpo basura.
 */

require __DIR__ . '/../../vendor/autoload.php';

use OpenClockIn\Seal\FixtureTransport;
use OpenClockIn\Seal\TransportException;

$modeFile = getenv('FAKE_PSC_MODE_FILE');
$mode = $modeFile === false ? 'ok' : trim((string) @file_get_contents($modeFile));
$body = file_get_contents('php://input');

switch ($mode) {
    case 'basic-auth':
        // Autenticación básica: el servidor exige la cabecera y no firma nada sin ella. Sirve
        // para comprobar que el registro de proveedores manda la credencial del secreto y no
        // la guarda en la base.
        $expected = getenv('FAKE_PSC_BASIC');
        $sent = $_SERVER['HTTP_AUTHORIZATION'] ?? '';
        if ($expected === false || $expected === '' || $sent !== 'Basic ' . base64_encode($expected)) {
            http_response_code(401);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'falta la credencial del proveedor';

            return;
        }
        // Y con la credencial buena, firma como en `ok`.
        // no break

    case 'ok':
        try {
            $reply = (new FixtureTransport((string) getenv('FAKE_PSC_TSA_DIR')))->query((string) $body);
        } catch (TransportException $e) {
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'no se pudo firmar: ' . $e->getMessage();

            return;
        } catch (Throwable $e) {
            // Una TSA incompleta o mal configurada es un 400 con el motivo, no una página de
            // error de PHP con código 200: eso último confunde al cliente y a quien depura.
            http_response_code(400);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'el PSC falso no pudo firmar: ' . $e->getMessage();

            return;
        }
        header('Content-Type: application/timestamp-reply');
        echo $reply;

        return;

    case 'garbage':
        header('Content-Type: application/timestamp-reply');
        echo 'esto no es un TimeStampResp';

        return;

    case 'wrong-type':
        header('Content-Type: text/html; charset=utf-8');
        echo '<html><body>Portal cautivo</body></html>';

        return;

    case 'http-500':
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'el PSC se cayó';

        return;

    case 'http-400':
        http_response_code(400);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'petición inaceptable';

        return;

    default:
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        echo 'modo desconocido: ' . $mode;
}
