<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

/**
 * Cómo se le pide un sello al PSC.
 *
 * Entra un `TimeStampReq` en DER y sale un `TimeStampResp` en DER, sin interpretarlos: eso
 * lo hacen `TimeStampRequest` y `TimeStampResponse`. La interfaz existe para que el mismo
 * código de sellado hable con un PSC por HTTPS y con la TSA local de pruebas, y para que una
 * prueba pueda fingir una caída sin montar un servidor.
 */
interface TimestampTransport
{
    /**
     * Envía un `TimeStampReq` (RFC 3161 §2.4.1) y devuelve el `TimeStampResp` tal cual.
     *
     * @throws TransportException si no hubo respuesta utilizable
     */
    public function query(string $requestDer): string;

    /** Para los mensajes de error y `--status`: a quién se le está pidiendo el sello. */
    public function describe(): string;

    /**
     * Verdadero si los tokens que emite no los firma un PSC (TSA local, respuesta grabada).
     * El producto lo usa para negarse a arrancar en producción.
     */
    public function isTestDouble(): bool;
}
