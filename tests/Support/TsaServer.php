<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * `bin/tsa-serve` arrancado de verdad, escuchando en un puerto propio, con su reloj falso y
 * su directorio. Lo levantan las pruebas que necesitan medir el camino HTTP completo
 * (petición, token firmado, verificación con la CA, serie que crece, credencial).
 *
 * Habla HTTP a mano con `stream_socket_client` en vez de usar `HttpTransport` porque hay
 * pruebas que necesitan **ver el código de estado** (401, 405, 415), y el transporte del
 * producto los traduce a excepciones a propósito.
 */
final class TsaServer
{
    /** @var resource|null */
    private $process = null;

    /** @var list<string> */
    private array $arguments;

    /** @var array<string, string> */
    private array $environment;

    /**
     * @param array{bind?: string, secret?: string, max_skew?: float, allow_unsynced?: bool} $options
     */
    private function __construct(
        private readonly string $directory,
        private readonly string $ntpServer,
        private readonly array $options,
        private readonly int $port,
        private readonly string $logFile,
    ) {
        $this->arguments = [PHP_BINARY, dirname(__DIR__, 2) . '/bin/tsa-serve'];
        $this->arguments[] = '--dir=' . $directory;
        $this->arguments[] = '--port=' . $port;
        $this->arguments[] = '--bind=' . ($options['bind'] ?? '127.0.0.1');
        $this->arguments[] = '--ntp=' . $ntpServer;
        if (isset($options['max_skew'])) {
            $this->arguments[] = '--max-skew=' . (string) $options['max_skew'];
        }
        if (($options['allow_unsynced'] ?? false) === true) {
            $this->arguments[] = '--allow-unsynced';
        }

        $this->environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
            'OPENCLOCKIN_TSA_SECRET' => $options['secret'] ?? '',
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * @param array{bind?: string, secret?: string, max_skew?: float, allow_unsynced?: bool} $options
     */
    public static function start(InstanceTsa $tsa, string $ntpServer, array $options = []): self
    {
        $server = new self(
            $tsa->directory,
            $ntpServer,
            $options,
            self::freePort(),
            (string) tempnam(sys_get_temp_dir(), 'oc-tsa-serve-'),
        );

        $server->spawn();
        $server->waitUntilReady();

        return $server;
    }

    public function url(): string
    {
        return 'http://' . $this->host() . ':' . $this->port . '/';
    }

    public function port(): int
    {
        return $this->port;
    }

    /** Reinicia el servicio **con el mismo directorio y el mismo puerto**: la serie tiene que seguir. */
    public function restart(): void
    {
        $this->stop();
        // El puerto queda en TIME_WAIT un instante; se reintenta el bind hasta que entra.
        $deadline = microtime(true) + 5.0;
        while (true) {
            try {
                $this->spawn();
                $this->waitUntilReady();

                return;
            } catch (RuntimeException $exception) {
                if (microtime(true) > $deadline) {
                    throw $exception;
                }
                usleep(150_000);
            }
        }
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        $this->process = null;
    }

    public function log(): string
    {
        $log = @file_get_contents($this->logFile);

        return $log === false ? '' : $log;
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    public function request(string $method, string $target, string $body = '', array $headers = []): array
    {
        $socket = @stream_socket_client('tcp://' . $this->host() . ':' . $this->port, $errorCode, $errorMessage, 5.0);
        if (! is_resource($socket)) {
            throw new RuntimeException(sprintf('no se pudo conectar a la TSA: %s', $errorMessage));
        }

        stream_set_timeout($socket, 10);

        $head = sprintf("%s %s HTTP/1.1\r\nHost: %s\r\nConnection: close\r\nContent-Length: %d\r\n", $method, $target, $this->host(), strlen($body));
        foreach ($headers as $name => $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }
        fwrite($socket, $head . "\r\n" . $body);

        $raw = '';
        while (! feof($socket)) {
            $chunk = fread($socket, 8192);
            if ($chunk === false) {
                break;
            }
            $raw .= $chunk;
        }
        fclose($socket);

        return self::parse($raw);
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function parse(string $raw): array
    {
        // Una respuesta interina (`100 Continue`) viene antes de la de verdad: se salta.
        while (true) {
            $split = strpos($raw, "\r\n\r\n");
            if ($split === false) {
                throw new RuntimeException('la TSA no devolvió una respuesta HTTP completa: ' . substr($raw, 0, 200));
            }

            $headBlock = substr($raw, 0, $split);
            $lines = explode("\r\n", $headBlock);
            $statusLine = (string) array_shift($lines);
            preg_match('#^HTTP/1\.1 (\d{3})#', $statusLine, $matches);
            $status = (int) ($matches[1] ?? 0);

            if ($status >= 100 && $status < 200) {
                $raw = substr($raw, $split + 4);
                continue;
            }

            $parsed = [];
            foreach ($lines as $line) {
                $separator = strpos($line, ':');
                if ($separator !== false) {
                    $parsed[strtolower(trim(substr($line, 0, $separator)))] = trim(substr($line, $separator + 1));
                }
            }

            return [
                'status' => $status,
                'headers' => $parsed,
                'body' => substr($raw, $split + 4),
            ];
        }
    }

    /** @return array<string, mixed> */
    public function health(): array
    {
        $response = $this->request('GET', '/salud');
        /** @var array<string, mixed> $payload */
        $payload = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);

        return $payload;
    }

    private function host(): string
    {
        return '127.0.0.1';
    }

    private function spawn(): void
    {
        $process = proc_open(
            $this->arguments,
            [1 => ['file', $this->logFile, 'a'], 2 => ['file', $this->logFile, 'a']],
            $pipes,
            dirname(__DIR__, 2),
            $this->environment,
        );

        if (! is_resource($process)) {
            throw new RuntimeException('no se pudo lanzar bin/tsa-serve');
        }

        $this->process = $process;
    }

    private function waitUntilReady(): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            try {
                $response = $this->request('GET', '/salud');
                if ($response['status'] === 200) {
                    return;
                }
            } catch (RuntimeException) {
                // todavía no escucha
            }
            usleep(100_000);
        }

        throw new RuntimeException('la TSA no empezó a escuchar en el puerto ' . $this->port . ":\n" . $this->log());
    }

    public static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if (! is_resource($socket)) {
            throw new RuntimeException('no se pudo reservar un puerto: ' . $errorMessage);
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }
}
