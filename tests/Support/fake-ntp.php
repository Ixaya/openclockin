<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

/**
 * Servidor SNTP de pruebas (RFC 5905, modo servidor) para medir la compuerta del reloj de
 * `bin/tsa-serve` sin depender de internet.
 *
 * Contesta a cualquier petición de 48 bytes con la hora de esta máquina **más** el desfase
 * que se le diga, así que sirve para los dos casos: `FAKE_NTP_OFFSET=0` es una fuente de
 * hora buena y `FAKE_NTP_OFFSET=600` es un reloj que va diez minutos por detrás.
 *
 * Variables: FAKE_NTP_PORT (obligatoria), FAKE_NTP_OFFSET (segundos, por omisión 0),
 * FAKE_NTP_STRATUM (por omisión 2; 0 simula un Kiss-o'-Death).
 *
 * No se versiona ninguna clave ni hace falta: esto no firma nada, sólo dice la hora.
 */

$port = (int) getenv('FAKE_NTP_PORT');
$offset = (float) (getenv('FAKE_NTP_OFFSET') === false ? '0' : getenv('FAKE_NTP_OFFSET'));
$stratum = (int) (getenv('FAKE_NTP_STRATUM') === false ? '2' : getenv('FAKE_NTP_STRATUM'));

if ($port < 1) {
    fwrite(STDERR, "fake-ntp: falta FAKE_NTP_PORT\n");
    exit(2);
}

$socket = stream_socket_server('udp://127.0.0.1:' . $port, $errorCode, $errorMessage, STREAM_SERVER_BIND);
if ($socket === false) {
    fwrite(STDERR, sprintf("fake-ntp: no se pudo escuchar en %d: %s\n", $port, $errorMessage));
    exit(1);
}

fwrite(STDOUT, sprintf("fake-ntp escuchando en 127.0.0.1:%d con desfase %+.0f s\n", $port, $offset));

while (true) {
    $request = @stream_socket_recvfrom($socket, 1024, 0, $peer);
    if ($request === false || strlen($request) < 48) {
        continue;
    }

    $now = microtime(true) + $offset;
    $seconds = (int) floor($now) + 2_208_988_800;
    $fraction = (int) round(($now - floor($now)) * 4_294_967_296);
    $stamp = pack('NN', $seconds, $fraction);

    $reply = str_repeat("\0", 48);
    $reply[0] = chr(0x24);         // LI = 0, VN = 4, Mode = 4 (servidor)
    $reply[1] = chr(max(0, $stratum) & 0xFF);
    $reply[2] = chr(6);            // poll
    $reply[3] = chr(0xEC);         // precisión: 2^-20 s
    $reply = substr_replace($reply, $stamp, 16, 8);  // reference
    $reply = substr_replace($reply, substr($request, 40, 8), 24, 8); // originate (eco)
    $reply = substr_replace($reply, $stamp, 32, 8);  // receive
    $reply = substr_replace($reply, $stamp, 40, 8);  // transmit

    @stream_socket_sendto($socket, $reply, 0, $peer);
}
