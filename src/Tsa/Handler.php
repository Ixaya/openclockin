<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

/**
 * Lo que hace la TSA con cada petición HTTP. Sin sockets: esto se puede probar sin red.
 *
 * Tres rutas y ninguna más:
 *   · `POST /` con `application/timestamp-query` → `application/timestamp-reply` (RFC 3161 §3.4).
 *     Es la única que firma, y la única que pide credencial cuando hay una configurada.
 *   · `GET /salud` → estado para un healthcheck: servicio, nivel que declara, política y
 *     serie. Público a propósito (no lleva datos de nadie y un supervisor tiene que poder
 *     preguntar), y sin credencial, porque un healthcheck que necesita secreto acaba con
 *     el secreto en un `curl` de la línea de órdenes.
 *   · cualquier otra cosa → 404, dicho como tal.
 *
 * Lo que **no** hace, a propósito: registrar el cuerpo de la petición. Lo que viaja es una
 * huella SHA-256 y nada más, pero el log de un servidor no es el sitio donde se guarda la
 * evidencia de nadie.
 */
final class Handler
{
    /**
     * @param string|null $secret credencial de instancia; null = sin credencial (sólo loopback)
     * @param array{reloj: string, reloj_comprobado: bool, nivel: string} $health
     */
    public function __construct(
        private readonly Signer $signer,
        private readonly ?string $secret,
        private readonly array $health,
    ) {
    }

    /**
     * @param array<string, string> $headers cabeceras con el nombre en minúsculas
     */
    public function handle(string $method, string $target, array $headers, string $body): Response
    {
        $path = parse_url($target, PHP_URL_PATH);
        $path = is_string($path) && $path !== '' ? $path : '/';
        $method = strtoupper($method);

        if ($path === '/salud') {
            if ($method !== 'GET' && $method !== 'HEAD') {
                return Response::empty(405, ['Allow' => 'GET, HEAD']);
            }

            return Response::json(200, array_merge([
                'ok' => true,
                'servicio' => 'tsa-propia',
                'autenticacion' => $this->secret !== null,
                'politica' => $this->signer->policy(),
                'serie' => $this->signer->serial(),
                'nota' => 'sello propio de la instancia: no es una constancia NOM-151',
            ], $this->health));
        }

        if ($path !== '/') {
            return Response::text(404, 'no encontrado: la TSA sólo atiende POST / y GET /salud');
        }

        if ($method !== 'POST') {
            return Response::empty(405, ['Allow' => 'POST']);
        }

        if (! $this->authorized($headers['authorization'] ?? '')) {
            return Response::text(401, 'falta la credencial de la instancia', [
                'WWW-Authenticate' => 'Bearer realm="tsa-propia"',
            ]);
        }

        $contentType = strtolower(trim(explode(';', $headers['content-type'] ?? '')[0]));
        if ($contentType !== 'application/timestamp-query') {
            return Response::text(415, sprintf(
                'el cuerpo tiene que venir como application/timestamp-query (llegó "%s")',
                $contentType === '' ? 'sin tipo' : $contentType,
            ));
        }

        if ($body === '') {
            return Response::text(400, 'la petición de sello está vacía');
        }

        try {
            $reply = $this->signer->respond($body);
        } catch (SigningFailed $exception) {
            // Un 400 dice «esta petición no la firmo» sin inventar un TimeStampResp: fabricar
            // uno de rechazo sin poder firmarlo sería peor que decir la verdad.
            return Response::text(400, $exception->getMessage());
        }

        return Response::bytes(200, $reply, 'application/timestamp-reply');
    }

    private function authorized(string $authorization): bool
    {
        if ($this->secret === null) {
            return true;
        }

        $authorization = trim($authorization);
        if (stripos($authorization, 'bearer ') !== 0) {
            return false;
        }

        return hash_equals($this->secret, trim(substr($authorization, 7)));
    }
}
