<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * Un servidor SNTP falso con el desfase que se le diga, para medir la compuerta del reloj
 * de `bin/tsa-serve` sin depender de internet ni del reloj del contenedor.
 *
 * El cliente SNTP del producto pregunta de verdad por UDP y esto contesta de verdad: lo
 * único falso es la hora, y es lo que se está midiendo.
 */
final class FakeNtp
{
    /** @var resource|null */
    private $process = null;

    private function __construct(public readonly string $server)
    {
    }

    public static function start(float $offsetSeconds, int $stratum = 2): self
    {
        $port = self::freeUdpPort();

        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fake-ntp.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'FAKE_NTP_PORT' => (string) $port,
                'FAKE_NTP_OFFSET' => (string) $offsetSeconds,
                'FAKE_NTP_STRATUM' => (string) $stratum,
            ],
        );

        if (! is_resource($process)) {
            throw new RuntimeException('no se pudo levantar el servidor NTP falso');
        }

        $fake = new self('127.0.0.1:' . $port);
        $fake->process = $process;
        $fake->waitUntilListening($port);

        return $fake;
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    private static function freeUdpPort(): int
    {
        $socket = stream_socket_server('udp://127.0.0.1:0', $errorCode, $errorMessage, STREAM_SERVER_BIND);
        if (! is_resource($socket)) {
            throw new RuntimeException('no se pudo reservar un puerto UDP: ' . $errorMessage);
        }

        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /** No hay forma de preguntarle «¿ya escuchas?» sin ser un cliente SNTP: se sondea así. */
    private function waitUntilListening(int $port): void
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $socket = @stream_socket_client('udp://127.0.0.1:' . $port, $errorCode, $errorMessage, 0.2);
            if (is_resource($socket)) {
                $request = str_repeat("\0", 48);
                $request[0] = chr(0x1B);
                if (@fwrite($socket, $request) === 48) {
                    stream_set_timeout($socket, 0, 200_000);
                    $reply = @fread($socket, 48);
                    fclose($socket);
                    if (is_string($reply) && strlen($reply) >= 48) {
                        return;
                    }
                } else {
                    fclose($socket);
                }
            }
            usleep(50_000);
        }

        throw new RuntimeException('el servidor NTP falso no contestó en 127.0.0.1:' . $port);
    }
}
