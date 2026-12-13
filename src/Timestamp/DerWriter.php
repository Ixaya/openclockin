<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Codificador DER mínimo: sólo lo que RFC 3161 necesita para construir un TimeStampReq.
 */
final class DerWriter
{
    public static function tlv(int $tag, string $value): string
    {
        return chr($tag) . self::length(strlen($value)) . $value;
    }

    public static function length(int $length): string
    {
        if ($length < 0 || $length > 0xFFFFFFFF) {
            throw new TimestampException('Longitud DER fuera de rango');
        }

        if ($length < 0x80) {
            return chr($length);
        }

        $encoded = ltrim(pack('N', $length), "\x00");

        return chr(0x80 | strlen($encoded)) . $encoded;
    }

    public static function sequence(string ...$children): string
    {
        return self::tlv(DerElement::TAG_SEQUENCE, implode('', $children));
    }

    public static function set(string ...$children): string
    {
        return self::tlv(DerElement::TAG_SET, implode('', $children));
    }

    public static function octetString(string $bytes): string
    {
        return self::tlv(DerElement::TAG_OCTET_STRING, $bytes);
    }

    public static function null(): string
    {
        return self::tlv(DerElement::TAG_NULL, '');
    }

    public static function boolean(bool $value): string
    {
        return self::tlv(DerElement::TAG_BOOLEAN, $value ? "\xFF" : "\x00");
    }

    public static function oid(string $dotted): string
    {
        return self::tlv(DerElement::TAG_OID, Oid::encode($dotted));
    }

    /**
     * BIT STRING con los bits significativos en orden de DER (bit 0 = MSB del primer octeto).
     *
     * @param list<int> $bitPositions
     */
    public static function bitStringFromBitPositions(array $bitPositions): string
    {
        if ($bitPositions === []) {
            return self::tlv(DerElement::TAG_BIT_STRING, "\x00");
        }

        $highest = max($bitPositions);
        $bytes = array_fill(0, intdiv($highest, 8) + 1, 0);

        foreach ($bitPositions as $bit) {
            if ($bit < 0) {
                throw new TimestampException('Posición de bit negativa');
            }

            $bytes[intdiv($bit, 8)] |= 1 << (7 - ($bit % 8));
        }

        $packed = implode('', array_map(static fn (int $byte): string => chr($byte), $bytes));
        $unused = 7 - ($highest % 8);

        return self::tlv(DerElement::TAG_BIT_STRING, chr($unused) . $packed);
    }

    public static function generalizedTimeUtc(\DateTimeImmutable $time): string
    {
        return self::tlv(
            DerElement::TAG_GENERALIZED_TIME,
            $time->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis') . 'Z',
        );
    }

    public static function explicitContext(int $number, string $encodedChild): string
    {
        if ($number < 0 || $number > 30) {
            throw new TimestampException('Número de contexto fuera de rango');
        }

        return self::tlv(0xA0 | $number, $encodedChild);
    }

    /**
     * INTEGER no negativo a partir de un entero de PHP.
     */
    public static function integer(int $value): string
    {
        if ($value < 0) {
            throw new TimestampException('Sólo se codifican INTEGER no negativos');
        }

        return self::tlv(DerElement::TAG_INTEGER, self::positiveIntegerBytes((string) $value));
    }

    /**
     * INTEGER no negativo a partir de una cadena decimal (para nonce y serial largos).
     */
    public static function integerFromDecimal(string $decimal): string
    {
        if (preg_match('/^(0|[1-9][0-9]*)$/', $decimal) !== 1) {
            throw new TimestampException(sprintf('Entero decimal no válido: "%s"', $decimal));
        }

        return self::tlv(DerElement::TAG_INTEGER, self::positiveIntegerBytes($decimal));
    }

    private static function positiveIntegerBytes(string $decimal): string
    {
        $digits = ltrim($decimal, '0');
        $magnitude = '';

        while ($digits !== '') {
            $carry = 0;
            $quotient = '';

            for ($i = 0, $n = strlen($digits); $i < $n; $i++) {
                $current = $carry * 10 + (int) $digits[$i];
                $quotient .= (string) intdiv($current, 256);
                $carry = $current % 256;
            }

            $magnitude = chr($carry) . $magnitude;
            $digits = ltrim($quotient, '0');
        }

        if ($magnitude === '') {
            return "\x00";
        }

        if ((ord($magnitude[0]) & 0x80) !== 0) {
            $magnitude = "\x00" . $magnitude;
        }

        return $magnitude;
    }
}
