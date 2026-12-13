<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Codificación y decodificación de OBJECT IDENTIFIER (X.690 §8.19) en forma canónica.
 */
final class Oid
{
    /**
     * @return string bytes del contenido del OID (sin tag ni longitud)
     */
    public static function encode(string $dotted): string
    {
        $arcs = explode('.', $dotted);

        if (count($arcs) < 2) {
            throw new TimestampException(sprintf('OID incompleto: "%s"', $dotted));
        }

        foreach ($arcs as $arc) {
            if (preg_match('/^(0|[1-9][0-9]*)$/', $arc) !== 1) {
                throw new TimestampException(sprintf('OID no canónico: "%s"', $dotted));
            }
        }

        $first = (int) $arcs[0];
        $second = (int) $arcs[1];

        if ($first > 2) {
            throw new TimestampException(sprintf('Primer arco de OID fuera de rango en "%s"', $dotted));
        }

        if ($first < 2 && $second > 39) {
            throw new TimestampException(sprintf('Segundo arco de OID fuera de rango en "%s"', $dotted));
        }

        $encoded = self::base128($first * 40 + $second);

        for ($i = 2, $n = count($arcs); $i < $n; $i++) {
            $encoded .= self::base128((int) $arcs[$i]);
        }

        return $encoded;
    }

    public static function decode(string $bytes): string
    {
        if ($bytes === '') {
            throw new TimestampException('OID vacío');
        }

        $arcs = [];
        $value = 0;
        $atStart = true;

        for ($i = 0, $n = strlen($bytes); $i < $n; $i++) {
            $byte = ord($bytes[$i]);

            if ($atStart && $byte === 0x80) {
                throw new TimestampException('OID con arco no mínimo (cero a la izquierda)');
            }

            $value = ($value << 7) | ($byte & 0x7F);
            $atStart = false;

            if (($byte & 0x80) === 0) {
                $arcs[] = $value;
                $value = 0;
                $atStart = true;
            }
        }

        if (!$atStart) {
            throw new TimestampException('OID truncado');
        }

        $first = $arcs[0] < 40 ? 0 : ($arcs[0] < 80 ? 1 : 2);
        $arcs[0] -= $first * 40;

        array_unshift($arcs, $first);

        return implode('.', $arcs);
    }

    private static function base128(int $value): string
    {
        if ($value < 0) {
            throw new TimestampException('Arco de OID negativo');
        }

        $out = chr($value & 0x7F);
        $value >>= 7;

        while ($value > 0) {
            $out = chr(0x80 | ($value & 0x7F)) . $out;
            $value >>= 7;
        }

        return $out;
    }
}
