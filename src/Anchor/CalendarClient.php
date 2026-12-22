<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use OpenClockIn\Seal\TransportException;

/**
 * Las tres llamadas de red que necesita un anclaje, y nada más.
 *
 *   · `submit()`  — manda la huella a un calendario de OpenTimestamps (`POST /digest`).
 *   · `fetch()`   — pregunta por un compromiso ya registrado (`GET /timestamp/<hex>`), que es
 *                   como se mejora una prueba pendiente a confirmada.
 *   · `header()`  — trae la cabecera de un bloque de Bitcoin de un explorador público, para
 *                   guardarla con la prueba y poder verificarla después **sin red**.
 *
 * Lo último merece decirse: la cabecera se pide una vez, al mejorar la prueba, y se guarda en
 * la evidencia. Verificar no habla con nadie.
 *
 * No hay dependencia nueva: los envoltorios de flujo de PHP hacen esto. Y no se manda nunca
 * nada más que la huella de 32 bytes o el compromiso que el propio calendario devolvió.
 */
final class CalendarClient
{
    public const ACCEPT = 'application/vnd.opentimestamps.v1';

    public function __construct(
        private readonly int $timeoutSeconds = 20,
        private readonly string $userAgent = 'OpenClockIn/1 (+anchoring)',
    ) {
    }

    /**
     * Manda una huella a un calendario. Devuelve la respuesta en crudo, que es un árbol de
     * operaciones ya serializado (no un `.ots`: le falta la cabecera, que pone `OtsProof`).
     *
     * @throws TransportException
     */
    public function submit(string $calendarUrl, string $digestRaw): string
    {
        if (strlen($digestRaw) !== 32) {
            throw TransportException::permanent('a un calendario sólo se le manda una huella SHA-256 de 32 bytes');
        }

        return $this->request(
            rtrim($calendarUrl, '/') . '/digest',
            'POST',
            $digestRaw,
            self::ACCEPT,
        );
    }

    /**
     * Pregunta por un compromiso ya registrado. Un 404 significa que el calendario todavía no lo
     * tiene: eso es transitorio (el calendario puede estar agregando), no un fallo de la prueba.
     *
     * @throws TransportException
     */
    public function fetch(string $calendarUrl, string $commitmentHex): string
    {
        return $this->request(
            rtrim($calendarUrl, '/') . '/timestamp/' . strtolower($commitmentHex),
            'GET',
            null,
            self::ACCEPT,
        );
    }

    /**
     * La cabecera del bloque `$height`, en hex, de un explorador (por omisión
     * `blockstream.info`). Es lo único que se pide fuera del calendario, y sólo al mejorar una
     * prueba: verificar después no sale a la red.
     *
     * @throws TransportException
     */
    public function header(string $sourceUrl, int $height): string
    {
        $base = rtrim($sourceUrl, '/');
        $hash = trim($this->request($base . '/block-height/' . $height, 'GET', null, 'text/plain'));
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            throw TransportException::transient(sprintf(
                'el explorador no devolvió el hash del bloque %d («%s»)',
                $height,
                substr($hash, 0, 80),
            ));
        }

        $header = trim($this->request($base . '/block/' . $hash . '/header', 'GET', null, 'text/plain'));
        if (preg_match('/^[0-9a-f]{160}$/', $header) !== 1) {
            throw TransportException::transient(sprintf(
                'el explorador no devolvió una cabecera de 80 bytes para el bloque %d',
                $height,
            ));
        }

        return $header;
    }

    /**
     * Un POST con un cuerpo JSON y respuesta JSON. Lo usa el registro de transparencia; el
     * calendario de OpenTimestamps tiene su propio verbo (`submit`).
     *
     * @throws TransportException
     */
    public function postJson(string $url, string $json): string
    {
        return $this->request($url, 'POST', $json, 'application/json', 'application/json');
    }

    /** @throws TransportException */
    private function request(string $url, string $method, ?string $body, string $accept, ?string $contentType = null): string
    {
        $headers = [
            'Accept: ' . $accept,
            'User-Agent: ' . $this->userAgent,
        ];

        if ($body !== null) {
            // El cliente de referencia manda la huella como cuerpo en crudo con este tipo; los
            // calendarios lo aceptan así (medido contra los cuatro públicos). El registro de
            // transparencia pide JSON, así que aquí manda el tipo que se le diga.
            $headers[] = 'Content-Type: ' . ($contentType ?? 'application/x-www-form-urlencoded');
            $headers[] = 'Content-Length: ' . strlen($body);
        }

        $options = [
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers) . "\r\n",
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

        if ($body !== null) {
            $options['http']['content'] = $body;
        }

        $response = @file_get_contents($url, false, stream_context_create($options));
        /** @var list<string> $lines */
        $lines = $http_response_header ?? [];
        $status = 0;

        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\d(?:\.\d)?\s+(\d{3})#i', $line, $matches) === 1) {
                $status = (int) $matches[1];
            }
        }

        if ($response === false || $status === 0) {
            throw TransportException::transient(sprintf(
                'no se pudo hablar con %s: %s',
                $url,
                error_get_last()['message'] ?? 'sin detalle',
            ));
        }

        if ($status === 404) {
            // Todavía no lo tiene; puede tenerlo en la siguiente pasada.
            throw TransportException::transient(sprintf('%s contestó 404: el compromiso aún no está publicado', $url));
        }

        if ($status === 429 || $status >= 500) {
            throw TransportException::transient(sprintf('%s contestó HTTP %d', $url, $status));
        }

        if ($status !== 200) {
            throw TransportException::permanent(sprintf(
                '%s rechazó la petición con HTTP %d: reintentarla igual no la arregla',
                $url,
                $status,
            ));
        }

        if ($response === '') {
            throw TransportException::transient(sprintf('%s contestó 200 con el cuerpo vacío', $url));
        }

        return $response;
    }
}
