<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

/**
 * La compuerta del reloj.
 *
 * Una TSA firma la hora que tiene. Si su reloj va mal, el sello es criptográficamente
 * perfecto y falso en lo único que aporta: el instante. Por eso `bin/tsa-serve` pregunta
 * la hora a un servidor NTP independiente **antes de escuchar** y se niega a arrancar si
 * el desfase pasa del umbral, o si no consigue referencia ninguna.
 *
 * El umbral no es un adorno: por debajo de él, la `accuracy` que declara el token
 * (`accuracy = secs:1` en `tsa.cnf`) sigue siendo cierta; por encima, el token estaría
 * afirmando una precisión que no tiene.
 */
final class ClockGuard
{
    public function __construct(private readonly NtpClient $client = new NtpClient())
    {
    }

    /**
     * @param list<string> $servers servidores de hora, en orden de preferencia
     *
     * @return array{ok: bool, offset_seconds: float|null, server: string|null, detail: string}
     */
    public function assess(array $servers, float $maxSkewSeconds): array
    {
        $tried = [];

        foreach ($servers as $server) {
            $measured = $this->client->measure($server);
            if ($measured === null) {
                $tried[] = $server;
                continue;
            }

            $offset = $measured['offset_seconds'];
            $absolute = abs($offset);

            if ($absolute > $maxSkewSeconds) {
                return [
                    'ok' => false,
                    'offset_seconds' => $offset,
                    'server' => $server,
                    'detail' => sprintf(
                        'el reloj de esta máquina va %s %.1f s respecto de %s y el umbral es %.1f s: '
                        . 'una TSA con el reloj desfasado firma el pasado',
                        $offset > 0 ? 'atrasado' : 'adelantado',
                        $absolute,
                        $server,
                        $maxSkewSeconds,
                    ),
                ];
            }

            return [
                'ok' => true,
                'offset_seconds' => $offset,
                'server' => $server,
                'detail' => sprintf(
                    'reloj a %+.3f s de %s (umbral %.1f s, ida y vuelta %.1f ms)',
                    $offset,
                    $server,
                    $maxSkewSeconds,
                    $measured['round_trip_seconds'] * 1000,
                ),
            ];
        }

        return [
            'ok' => false,
            'offset_seconds' => null,
            'server' => null,
            'detail' => $tried === []
                ? 'no hay ningún servidor NTP configurado (OPENCLOCKIN_TSA_NTP_SERVERS)'
                : 'ningún servidor NTP contestó (' . implode(', ', $tried) . '): sin una referencia '
                    . 'de hora independiente no se puede afirmar que el reloj sea el correcto',
        ];
    }

    /**
     * @param list<string> $servers
     *
     * @return array{offset_seconds: float|null, detail: string}
     *
     * @throws ClockUntrusted si el reloj no es fiable o no se pudo comprobar
     */
    public function assertTrustworthy(array $servers, float $maxSkewSeconds): array
    {
        $report = $this->assess($servers, $maxSkewSeconds);
        if ($report['ok'] !== true) {
            throw new ClockUntrusted($report['detail']);
        }

        return ['offset_seconds' => $report['offset_seconds'], 'detail' => $report['detail']];
    }
}
