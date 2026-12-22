<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

/**
 * El camino real: un POST al PSC con `application/timestamp-query` y la respuesta en
 * `application/timestamp-reply` (RFC 3161 §3.4).
 *
 * Va con los envoltorios de flujo de PHP y no con ext-curl a propósito: el producto no
 * declara `ext-curl` como dependencia y esto no necesita más que un POST con un cuerpo
 * binario. Lo que sí hace falta es que la respuesta se pueda distinguir de una página de
 * error, así que se comprueban las tres cosas que un PSC cumple y un proxy no:
 * código 200, tipo de contenido `application/timestamp-reply` y cuerpo no vacío.
 *
 * Qué se considera reparable y qué no:
 *  · conexión rechazada, DNS, tiempo agotado, 5xx, 408 y 429 → **transitorio** (se reintenta);
 *  · 400/415/422 → **permanente**: la petición que mandamos no le gusta al PSC y reintentar
 *    la misma da lo mismo;
 *  · 200 con el tipo de contenido equivocado o cuerpo vacío → **transitorio**: es lo que
 *    devuelve un proxy mal configurado o una página de cautiverio, y se arregla fuera.
 *
 * El token no se registra nunca en los mensajes de error: lo que se sella es la huella de
 * una marca, y el log de un servidor no es el sitio para la evidencia de nadie.
 */
final class HttpTransport implements TimestampTransport
{
    public const CONTENT_TYPE_QUERY = 'application/timestamp-query';
    public const CONTENT_TYPE_REPLY = 'application/timestamp-reply';

    /**
     * @param string|null $authorization valor ya montado de la cabecera (p. ej. «Basic …»)
     * @param array<string, string> $sslOptions opciones extra del contexto TLS (mTLS)
     */
    public function __construct(
        private readonly string $url,
        private readonly int $timeoutSeconds = 10,
        private readonly ?string $caFile = null,
        private readonly ?string $authorization = null,
        private readonly array $sslOptions = [],
    ) {
        if ($url === '') {
            throw new TransportRefused('HttpTransport necesita una URL de PSC');
        }
    }

    public function describe(): string
    {
        return $this->url;
    }

    public function isTestDouble(): bool
    {
        return false;
    }

    public function query(string $requestDer): string
    {
        if ($requestDer === '') {
            throw TransportException::permanent('la petición de sello está vacía');
        }

        $headers = [
            'Content-Type: ' . self::CONTENT_TYPE_QUERY,
            'Accept: ' . self::CONTENT_TYPE_REPLY,
            'Content-Length: ' . strlen($requestDer),
            'User-Agent: OpenClockIn/1',
        ];

        // La credencial del proveedor no se registra nunca: viaja en la cabecera y se acabó.
        // Lo que llega aquí ya viene resuelto desde el registro (`ProviderRegistry`), que la
        // lee del entorno; en la base no hay más que el NOMBRE del secreto.
        if ($this->authorization !== null) {
            $headers[] = 'Authorization: ' . $this->authorization;
        }

        $options = [
            'http' => [
                'method' => 'POST',
                'header' => implode("\r\n", $headers) . "\r\n",
                'content' => $requestDer,
                'timeout' => (float) $this->timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
                'protocol_version' => 1.1,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'SNI_enabled' => true,
            ],
        ];

        if ($this->caFile !== null) {
            $options['ssl']['cafile'] = $this->caFile;
        }

        // Certificado de cliente (mTLS) y demás opciones del proveedor, si las hay.
        foreach ($this->sslOptions as $key => $value) {
            $options['ssl'][$key] = $value;
        }

        $body = @file_get_contents($this->url, false, stream_context_create($options));
        /** @var list<string> $lines */
        $lines = $http_response_header ?? [];
        [$status, $contentType] = self::readResponseHead($lines);

        if ($body === false || $status === 0) {
            $reason = error_get_last()['message'] ?? 'sin detalle';
            throw TransportException::transient(sprintf(
                'no se pudo hablar con el PSC (%s): %s',
                $this->url,
                $reason,
            ));
        }

        if ($status >= 400 && $status < 500 && ! in_array($status, [408, 429], true)) {
            throw TransportException::permanent(sprintf(
                'el PSC rechazó la petición con HTTP %d: la petición no es aceptable y reintentarla no la arregla',
                $status,
            ));
        }

        if ($status !== 200) {
            throw TransportException::transient(sprintf('el PSC contestó HTTP %d', $status));
        }

        if ($contentType !== self::CONTENT_TYPE_REPLY) {
            throw TransportException::transient(sprintf(
                'la respuesta no es %s (llegó "%s"): algo entre nosotros y el PSC está sirviendo otra cosa',
                self::CONTENT_TYPE_REPLY,
                $contentType === '' ? 'sin tipo' : $contentType,
            ));
        }

        if ($body === '') {
            throw TransportException::transient('el PSC contestó 200 con el cuerpo vacío');
        }

        return $body;
    }

    /**
     * @param list<string> $lines cabeceras de `$http_response_header`
     *
     * @return array{0: int, 1: string} código de estado y tipo de contenido, en minúsculas
     */
    private static function readResponseHead(array $lines): array
    {
        $status = 0;
        $contentType = '';

        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', $line, $matches) === 1) {
                // Con redirecciones llegan varias cabeceras de estado: manda la última.
                $status = (int) $matches[1];
                $contentType = '';
                continue;
            }

            if (preg_match('/^content-type:\s*(.*)$/i', $line, $matches) === 1) {
                $contentType = strtolower(trim(explode(';', $matches[1])[0]));
            }
        }

        return [$status, $contentType];
    }
}
