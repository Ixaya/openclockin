<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

use RuntimeException;

/**
 * El servidor HTTP de la TSA: un socket, una petición a la vez, `Connection: close`.
 *
 * Es el servidor más pequeño que hace falta y no más. Lo que se pide es un RFC 3161 al que
 * le llega un POST binario y devuelve un binario; no hay sesiones, ni formularios, ni
 * ficheros estáticos, ni keep-alive que ganar. Lo que sí hay es HTTP/1.1 con
 * `Content-Length` obligatorio (sin `Transfer-Encoding`, que aquí no se acepta) y un tope
 * de cuerpo, para que un cliente no pueda llenar la memoria del proceso.
 *
 * **Una petición a la vez es deliberado**: la serie que firma `openssl` está protegida por
 * un candado, así que dos peticiones simultáneas se pondrían en fila igualmente; tenerlas
 * en fila en el socket ahorra procesos y hace que el log se lea en orden. Un TSA interno
 * que sella las marcas de una instalación no necesita más.
 *
 * No hay TLS. La TSA va detrás de un proxy que termina TLS, o escucha en loopback: su
 * clave privada y su credencial de instancia no viajan por la red abierta.
 */
final class HttpServer
{
    private const MAX_HEADER_BYTES = 16_384;
    private const MAX_BODY_BYTES = 1_048_576;

    /** @var array<int, string> */
    private const REASONS = [
        200 => 'OK',
        400 => 'Bad Request',
        401 => 'Unauthorized',
        404 => 'Not Found',
        405 => 'Method Not Allowed',
        411 => 'Length Required',
        413 => 'Payload Too Large',
        415 => 'Unsupported Media Type',
        431 => 'Request Header Fields Too Large',
        500 => 'Internal Server Error',
    ];

    /** @var callable(string): void */
    private $logger;

    public function __construct(
        private readonly Handler $handler,
        private readonly string $bind,
        private readonly int $port,
        private readonly float $clientTimeoutSeconds = 5.0,
        ?callable $logger = null,
    ) {
        $this->logger = $logger ?? static function (string $line): void {
            fwrite(STDERR, $line . "\n");
        };
    }

    /** La dirección a la que se puede apuntar con `curl`: útil para el arranque y las pruebas. */
    public function address(): string
    {
        return sprintf('http://%s:%d', str_contains($this->bind, ':') ? '[' . $this->bind . ']' : $this->bind, $this->port);
    }

    /**
     * @throws RuntimeException si no se pudo escuchar
     */
    public function serve(): never
    {
        $context = stream_context_create(['socket' => ['so_reuseaddr' => true, 'backlog' => 16]]);
        $address = sprintf(
            'tcp://%s:%d',
            str_contains($this->bind, ':') ? '[' . $this->bind . ']' : $this->bind,
            $this->port,
        );

        $server = @stream_socket_server(
            $address,
            $errorCode,
            $errorMessage,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN,
            $context,
        );
        if ($server === false) {
            throw new RuntimeException(sprintf(
                'no se pudo escuchar en %s: %s (¿puerto ocupado?)',
                $address,
                $errorMessage === '' ? 'error ' . $errorCode : $errorMessage,
            ));
        }

        ($this->logger)(sprintf('tsa-propia escuchando en %s', $this->address()));

        while (true) {
            $client = @stream_socket_accept($server, 5.0);
            if ($client === false) {
                // Un accept que expira no es un fallo: se vuelve a esperar.
                continue;
            }

            try {
                $this->serveOne($client);
            } catch (\Throwable $exception) {
                ($this->logger)('petición descartada: ' . $exception->getMessage());
            } finally {
                @fclose($client);
            }
        }
    }

    /** @param resource $client */
    private function serveOne($client): void
    {
        stream_set_blocking($client, true);
        $seconds = (int) $this->clientTimeoutSeconds;
        stream_set_timeout($client, $seconds, (int) round(($this->clientTimeoutSeconds - $seconds) * 1_000_000));

        $remote = (string) stream_socket_get_name($client, true);
        $startedAt = microtime(true);

        $request = $this->readRequest($client);
        if (is_array($request) === false) {
            $this->write($client, $request === '431'
                ? Response::text(431, 'la cabecera de la petición es demasiado grande')
                : Response::text(400, $request));
            ($this->logger)(sprintf('%s petición ilegible', $remote));

            return;
        }

        $response = $this->handler->handle($request['method'], $request['target'], $request['headers'], $request['body']);
        $this->write($client, $response, $request['method'] === 'HEAD');

        ($this->logger)(sprintf(
            '%s %s %s → %d (%.0f ms)',
            $remote,
            $request['method'],
            $request['target'],
            $response->status,
            (microtime(true) - $startedAt) * 1000,
        ));
    }

    /**
     * @param resource $client
     *
     * @return array{method: string, target: string, headers: array<string, string>, body: string}|string
     *         el string es el motivo por el que la petición no se pudo leer (400/431)
     */
    private function readRequest($client): array|string
    {
        $raw = '';
        while (! str_contains($raw, "\r\n\r\n")) {
            $chunk = fread($client, 4096);
            if ($chunk === false || $chunk === '') {
                return 'la petición llegó incompleta';
            }
            $raw .= $chunk;
            if (strlen($raw) > self::MAX_HEADER_BYTES) {
                return '431';
            }
        }

        [$head, $rest] = explode("\r\n\r\n", $raw, 2);
        $lines = explode("\r\n", $head);
        $requestLine = (string) array_shift($lines);

        if (preg_match('#^([A-Z]+) (\S+) HTTP/1\.[01]$#', $requestLine, $matches) !== 1) {
            return 'la línea de petición no es HTTP/1.x';
        }

        $headers = [];
        foreach ($lines as $line) {
            $separator = strpos($line, ':');
            if ($separator === false) {
                continue;
            }
            $name = strtolower(trim(substr($line, 0, $separator)));
            $value = trim(substr($line, $separator + 1));
            if ($name !== '') {
                $headers[$name] = $value;
            }
        }

        if (isset($headers['transfer-encoding'])) {
            return 'Transfer-Encoding no se acepta: mande Content-Length';
        }

        $length = $headers['content-length'] ?? '0';
        if (preg_match('/^\d+$/', $length) !== 1) {
            return 'Content-Length no es un número';
        }

        $wanted = (int) $length;
        if ($wanted > self::MAX_BODY_BYTES) {
            return 'el cuerpo pasa del tope de ' . self::MAX_BODY_BYTES . ' bytes';
        }

        // `curl` manda `Expect: 100-continue` en cuanto el cuerpo pasa de un kilobyte y espera
        // un segundo antes de enviarlo si nadie contesta. Se contesta: una petición RFC 3161
        // grande (con extensiones) no tiene por qué tardar un segundo de más.
        if (isset($headers['expect']) && stripos($headers['expect'], '100-continue') !== false) {
            @fwrite($client, "HTTP/1.1 100 Continue\r\n\r\n");
        }

        $body = $rest;
        while (strlen($body) < $wanted) {
            $chunk = fread($client, $wanted - strlen($body));
            if ($chunk === false || $chunk === '') {
                return 'el cuerpo llegó incompleto';
            }
            $body .= $chunk;
        }

        return [
            'method' => $matches[1],
            'target' => $matches[2],
            'headers' => $headers,
            'body' => substr($body, 0, $wanted),
        ];
    }

    /** @param resource $client */
    private function write($client, Response $response, bool $headOnly = false): void
    {
        $reason = self::REASONS[$response->status] ?? 'Unknown';
        $headers = array_merge([
            'Content-Length' => (string) strlen($response->body),
            'Cache-Control' => 'no-store',
            'Connection' => 'close',
            'X-Content-Type-Options' => 'nosniff',
        ], $response->headers);

        $head = sprintf("HTTP/1.1 %d %s\r\n", $response->status, $reason);
        foreach ($headers as $name => $value) {
            $head .= $name . ': ' . $value . "\r\n";
        }

        @fwrite($client, $head . "\r\n" . ($headOnly ? '' : $response->body));
        @fflush($client);
    }
}
