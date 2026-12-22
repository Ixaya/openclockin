<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

/**
 * Pregunta la hora a un servidor NTP por SNTP (RFC 5905 §7.3, modo cliente) y devuelve
 * cuánto va desfasado el reloj de esta máquina.
 *
 * Se hace aquí y no con `chronyc`/`ntpq` porque una TSA tiene que poder decir su desfase
 * aunque el demonio de hora no esté instalado: lo que necesita es una fuente de hora
 * independiente, no un servicio concreto. Una sola petición de 48 bytes por UDP, cuatro
 * segundos de reloj como máximo y se acabó.
 *
 * Límite conocido y no resuelto a propósito: la era NTP vuelve a cero en 2036. Para un
 * sello de 2026 sobra; el día que importe habrá que mirar la era, y hasta entonces esto
 * no finge soportarlo.
 */
final class NtpClient
{
    private const NTP_UNIX_EPOCH_DELTA = 2_208_988_800;

    public function __construct(private readonly float $timeoutSeconds = 2.0)
    {
    }

    /**
     * @param string $server `host` o `host:puerto`
     *
     * @return array{server: string, offset_seconds: float, round_trip_seconds: float}|null
     *         null si no hubo respuesta válida (sin red, tiempo agotado, estratos 0 o un
     *         paquete que no es de un servidor NTP)
     */
    public function measure(string $server): ?array
    {
        [$host, $port] = self::split($server);

        $socket = @stream_socket_client(
            sprintf('udp://%s:%d', $host, $port),
            $errorCode,
            $errorMessage,
            $this->timeoutSeconds,
        );
        if (! is_resource($socket)) {
            return null;
        }

        $seconds = (int) $this->timeoutSeconds;
        $micros = (int) round(($this->timeoutSeconds - $seconds) * 1_000_000);
        stream_set_timeout($socket, $seconds, $micros);

        // LI = 0 (sin aviso), VN = 3 (versión 3, compatible con todo), Mode = 3 (cliente).
        $request = str_repeat("\0", 48);
        $request[0] = chr(0x1B);

        $sentAt = microtime(true);
        $written = @fwrite($socket, $request);
        $reply = $written === 48 ? @fread($socket, 48) : false;
        $receivedAt = microtime(true);
        fclose($socket);

        if ($reply === false || strlen($reply) < 48) {
            return null;
        }

        $mode = ord($reply[0]) & 0x07;
        $stratum = ord($reply[1]);
        // Modo 4 es «servidor». Estrato 0 es un Kiss-o'-Death: el servidor pide que se pare,
        // y la hora de ese paquete no vale como referencia.
        if ($mode !== 4 || $stratum === 0) {
            return null;
        }

        $transmit = self::unixFromNtp(substr($reply, 40, 8));
        if ($transmit === null) {
            return null;
        }

        // El instante local que corresponde al instante del servidor es el punto medio entre
        // el envío y la recepción: así el retardo de ida y vuelta no se cuenta como desfase.
        $midpoint = ($sentAt + $receivedAt) / 2;

        return [
            'server' => $server,
            'offset_seconds' => $transmit - $midpoint,
            'round_trip_seconds' => $receivedAt - $sentAt,
        ];
    }

    /** @return array{0: string, 1: int} */
    private static function split(string $server): array
    {
        $trimmed = trim($server);
        if (str_contains($trimmed, ':')) {
            [$host, $port] = explode(':', $trimmed, 2);
            $port = (int) $port;

            return [$host, $port > 0 && $port <= 65535 ? $port : 123];
        }

        return [$trimmed, 123];
    }

    public static function unixFromNtp(string $eightBytes): ?float
    {
        if (strlen($eightBytes) < 8) {
            return null;
        }

        /** @var array{1: int} $whole */
        $whole = unpack('N', substr($eightBytes, 0, 4));
        /** @var array{1: int} $fraction */
        $fraction = unpack('N', substr($eightBytes, 4, 4));

        if ($whole[1] === 0) {
            return null;
        }

        return $whole[1] - self::NTP_UNIX_EPOCH_DELTA + $fraction[1] / 4_294_967_296;
    }
}
