<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * Un PSC falso por HTTP, levantado con `php -S`, que firma de verdad con una TSA local.
 *
 * Existe para las pruebas que necesitan **dos** proveedores a la vez con cadenas distintas:
 * cada uno es un servidor con su propio directorio de TSA, así que los tokens de uno no
 * verifican con la cadena del otro. Es la única forma honesta de comprobar que la cadena se
 * guarda con el sello y no se toma de la configuración del momento.
 */
final class FakePsc
{
    /** @var resource|null */
    private $process = null;

    private function __construct(
        public readonly string $url,
        private readonly string $host,
        private readonly string $modeFile,
    ) {
    }

    /** @param array<string, string> $serverEnvironment variables extra del servidor falso */
    public static function start(string $tsaDirectory, string $mode = 'ok', array $serverEnvironment = []): self
    {
        $port = self::freePort();
        $modeFile = tempnam(sys_get_temp_dir(), 'oc-mode-') ?: sys_get_temp_dir() . '/oc-mode';
        file_put_contents($modeFile, $mode);

        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fake-psc.php'],
            [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            dirname(__DIR__, 2),
            array_merge([
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            ], array_filter([
                'FAKE_PSC_TSA_DIR' => $tsaDirectory,
                'FAKE_PSC_MODE_FILE' => $modeFile,
            ], static fn (string $value): bool => $value !== ''), $serverEnvironment),
        );

        if (! is_resource($server)) {
            throw new RuntimeException('no se pudo levantar el PSC falso');
        }

        $fake = new self('http://127.0.0.1:' . $port . '/tst', 'tcp://127.0.0.1:' . $port, $modeFile);
        $fake->process = $server;
        $fake->waitUntilListening();

        return $fake;
    }

    /** Cambia lo que contesta (ok, garbage, wrong-type, http-400, http-500, basic-auth). */
    public function mode(string $mode): void
    {
        file_put_contents($this->modeFile, $mode);
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
        @unlink($this->modeFile);
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (! is_resource($socket)) {
            throw new RuntimeException('no se pudo reservar un puerto: ' . $error);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function waitUntilListening(): void
    {
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $client = @stream_socket_client($this->host, $errno, $error, 0.2);
            if (is_resource($client)) {
                fclose($client);

                return;
            }
            usleep(50_000);
        }

        throw new RuntimeException('el PSC falso no empezó a escuchar en ' . $this->host);
    }
}
