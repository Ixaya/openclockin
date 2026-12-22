<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use RuntimeException;

/**
 * Verificación **sin base de datos y sin red** de una prueba de anclaje de OpenTimestamps.
 *
 * Lo que se comprueba, y por qué cada cosa:
 *
 *  1. **La huella.** La prueba tiene que anclar exactamente la huella del documento (SHA-256).
 *     Si no, la prueba es de otro papel.
 *  2. **El camino.** Cada atestación se alcanza recalculando las operaciones desde la huella:
 *     si el camino no cuadra, la prueba no se sostiene. Esto no depende de nadie.
 *  3. **El bloque.** Una atestación de Bitcoin trae la altura y compromete la raíz de merkle del
 *     bloque. Con la cabecera del bloque —que viaja en el paquete de evidencia— se comprueba que
 *     la raíz coincide **y** que la cabecera cumple la prueba de trabajo que ella misma declara.
 *     Sin cabecera no se afirma nada: el estado es «sin verificar», nunca «verificado».
 *  4. **El instante.** La fecha del anclaje es la del bloque, no la del reloj de nadie.
 *
 * Lo que **no** se puede afirmar aquí, y por eso no se dice: que exista la cadena entera de
 * cabeceras hasta el bloque génesis (eso es un nodo SPV completo). La cabecera viaja con la
 * prueba y se comprueba contra sí misma; de dónde salió queda escrito en el recibo. Quien
 * quiera más, que verifique la cabecera con su propio nodo: el `.ots` es el mismo.
 */
final class OtsVerifier
{
    public const CONFIRMED = 'confirmed';
    public const PENDING = 'pending';
    public const UNVERIFIED = 'unverified';
    public const FAILED = 'failed';

    /**
     * @param array<int, string> $headers cabeceras de bloque por altura, en hex (80 bytes cada una)
     *
     * @return array{
     *     state: string,
     *     checks: list<array{id: string, ok: bool, detail: string}>,
     *     attestations: list<array<string, mixed>>,
     *     attested_at: string|null,
     *     tree: string
     * }
     */
    public static function verify(OtsProof $proof, string $digestHex, array $headers = []): array
    {
        $checks = [];
        $attestations = [];
        $attestedAt = null;
        $failed = false;
        $confirmed = false;
        $pending = false;
        $missingHeader = false;

        $digestOk = hash_equals($proof->digestHex(), strtolower($digestHex));
        $checks[] = [
            'id' => 'ancla·huella',
            'ok' => $digestOk,
            'detail' => $digestOk
                ? 'la prueba ancla la huella del documento (' . $proof->digestHex() . ')'
                : 'la prueba ancla ' . $proof->digestHex() . ' y el documento dice ' . strtolower($digestHex),
        ];

        if (! $digestOk) {
            return [
                'state' => self::FAILED,
                'checks' => $checks,
                'attestations' => [],
                'attested_at' => null,
                'tree' => $proof->describe(),
            ];
        }

        $described = $proof->attestations();
        $checks[] = [
            'id' => 'ancla·prueba',
            'ok' => $described !== [],
            'detail' => $described === []
                ? 'la prueba no lleva ninguna atestación: no acredita nada'
                : sprintf('%d atestación(es) en la prueba', count($described)),
        ];

        foreach ($described as $attestation) {
            $entry = $attestation;

            if ($attestation['type'] === 'pending') {
                $pending = true;
                $entry['verified'] = false;
                $entry['detail'] = 'solicitada al calendario; sin bloquear todavía';
                $attestations[] = $entry;

                continue;
            }

            if ($attestation['type'] !== 'bitcoin') {
                $entry['verified'] = false;
                $entry['detail'] = 'tipo de atestación no interpretado: no se cuenta como prueba';
                $attestations[] = $entry;

                continue;
            }

            $height = (int) $attestation['height'];
            $header = $headers[$height] ?? null;

            if ($header === null) {
                $missingHeader = true;
                $entry['verified'] = false;
                $entry['detail'] = sprintf(
                    'bloque %d: falta la cabecera para comprobar la raíz de merkle, así que no se afirma nada',
                    $height,
                );
                $attestations[] = $entry;

                continue;
            }

            $parsed = self::header($header, $height);

            // La atestación compromete la raíz de merkle en orden interno; la cabecera la guarda
            // al revés (como la muestra cualquier explorador).
            $expectedRoot = bin2hex(strrev((string) hex2bin($attestation['message'])));
            $rootOk = hash_equals($parsed['merkle_root'], $expectedRoot);
            $powOk = $parsed['pow_ok'];

            $entry['verified'] = $rootOk && $powOk;
            $entry['block_hash'] = $parsed['hash'];
            $entry['block_time'] = $parsed['time'];
            $entry['detail'] = ! $rootOk
                ? sprintf(
                    'bloque %d: la raíz de merkle de la cabecera (%s…) no es la que compromete la prueba (%s…)',
                    $height,
                    substr($parsed['merkle_root'], 0, 16),
                    substr($expectedRoot, 0, 16),
                )
                : ($powOk
                    ? sprintf('bloque %d: raíz de merkle y prueba de trabajo comprobadas (%s)', $height, $parsed['hash'])
                    : sprintf('bloque %d: la cabecera no cumple su propia prueba de trabajo', $height));

            if ($entry['verified']) {
                $confirmed = true;
                $attestedAt ??= $parsed['time'];
            } else {
                $failed = true;
            }

            $attestations[] = $entry;
        }

        $state = match (true) {
            $failed => self::FAILED,
            $confirmed => self::CONFIRMED,
            $missingHeader => self::UNVERIFIED,
            default => self::PENDING,
        };

        $checks[] = match ($state) {
            self::CONFIRMED => ['id' => 'ancla·bloque', 'ok' => true, 'detail' => 'hay al menos un bloque de Bitcoin que respalda la huella'],
            self::PENDING => ['id' => 'ancla·bloque', 'ok' => true, 'detail' => 'pendiente: el calendario la aceptó y aún no hay bloque. Acredita que se pidió, no un instante'],
            self::UNVERIFIED => ['id' => 'ancla·bloque', 'ok' => false, 'detail' => 'sin verificar: falta la cabecera del bloque para comprobar la prueba'],
            default => ['id' => 'ancla·bloque', 'ok' => false, 'detail' => 'la prueba no se sostiene contra la cabecera del bloque'],
        };

        return [
            'state' => $state,
            'checks' => $checks,
            'attestations' => $attestations,
            'attested_at' => $attestedAt,
            'tree' => $proof->describe(),
        ];
    }

    /**
     * Lee una cabecera de bloque de 80 bytes y comprueba su prueba de trabajo.
     *
     * @return array{height: int, hash: string, merkle_root: string, time: string, bits: string, nonce: int, pow_ok: bool}
     *
     * @throws RuntimeException si el hex no es una cabecera de bloque
     */
    public static function header(string $headerHex, int $height): array
    {
        $raw = @hex2bin(trim($headerHex));
        if ($raw === false || strlen($raw) !== 80) {
            throw new RuntimeException(sprintf(
                'la cabecera del bloque %d no son 80 bytes (%s)',
                $height,
                $raw === false ? 'no es hex' : strlen($raw) . ' bytes',
            ));
        }

        $reader = new OtsReader($raw);
        $reader->bytes(4);                                   // versión
        $reader->bytes(32);                                  // bloque anterior

        $merkleRoot = bin2hex(strrev($reader->bytes(32)));   // se guarda como la muestra un explorador

        $time = unpack('V', $reader->bytes(4));
        $bits = unpack('V', $reader->bytes(4));
        $nonce = unpack('V', $reader->bytes(4));

        $hash = bin2hex(strrev(hash('sha256', hash('sha256', $raw, true), true)));

        return [
            'height' => $height,
            'hash' => $hash,
            'merkle_root' => $merkleRoot,
            'time' => gmdate('Y-m-d\TH:i:s\Z', (int) $time[1]),
            'bits' => sprintf('%08x', (int) $bits[1]),
            'nonce' => (int) $nonce[1],
            'pow_ok' => self::meetsTarget($hash, (int) $bits[1]),
        ];
    }

    /**
     * ¿El hash cumple el objetivo que declara la cabecera? Se compara en hexadecimal, que evita
     * depender de extensiones de enteros grandes: el objetivo se rellena a 64 dígitos y se
     * comparan las cadenas.
     */
    private static function meetsTarget(string $hashHex, int $bits): bool
    {
        $exponent = ($bits >> 24) & 0xff;
        $mantissa = $bits & 0x007fffff;

        if ($mantissa === 0) {
            return false;
        }

        // objetivo = mantisa × 256^(exponente-3), en hexadecimal.
        $shift = $exponent - 3;
        $mantissaHex = dechex($mantissa);
        $target = $shift >= 0
            ? $mantissaHex . str_repeat('00', $shift)
            : substr($mantissaHex, 0, max(strlen($mantissaHex) + $shift * 2, 1));

        // Un objetivo se rellena por la IZQUIERDA (son los dígitos altos los que faltan).
        $target = str_pad(substr($target, 0, 64), 64, '0', STR_PAD_LEFT);

        return strcmp(substr($hashHex, 0, 64), $target) <= 0;
    }
}
