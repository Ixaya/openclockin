<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

/**
 * Una respuesta HTTP de la TSA: código, cabeceras y cuerpo, sin nada implícito.
 *
 * `Content-Length` y `Connection: close` los añade el servidor (`HttpServer`), no esto:
 * así no hay dos sitios calculando la misma longitud.
 */
final class Response
{
    /** @param array<string, string> $headers */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string $body,
    ) {
    }

    /** @param array<string, mixed> $payload */
    public static function json(int $status, array $payload): self
    {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

        return new self($status, ['Content-Type' => 'application/json; charset=utf-8'], $body . "\n");
    }

    public static function text(int $status, string $text, array $headers = []): self
    {
        return new self($status, array_merge(['Content-Type' => 'text/plain; charset=utf-8'], $headers), $text . "\n");
    }

    public static function bytes(int $status, string $bytes, string $contentType): self
    {
        return new self($status, ['Content-Type' => $contentType], $bytes);
    }

    public static function empty(int $status, array $headers = []): self
    {
        return new self($status, $headers, '');
    }
}
