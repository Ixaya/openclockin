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
 * Lector del formato binario de OpenTimestamps: enteros de longitud variable y cadenas con
 * longitud delante, con un cursor y un tope de longitud.
 *
 * Vive aparte porque lo usan tanto la prueba (`.ots`) como la cabecera de bloque, y porque
 * leer bytes de fuera exige no fiarse de lo que dice el fichero: cada lectura comprueba que
 * quedan bytes y que el tamaño pedido no es absurdo.
 */
final class OtsReader
{
    private int $offset = 0;

    public function __construct(private readonly string $bytes)
    {
    }

    public function length(): int
    {
        return strlen($this->bytes);
    }

    public function eof(): bool
    {
        return $this->offset >= strlen($this->bytes);
    }

    public function offset(): int
    {
        return $this->offset;
    }

    /** Lee exactamente `$count` bytes. */
    public function bytes(int $count): string
    {
        if ($count < 0 || $this->offset + $count > strlen($this->bytes)) {
            throw new RuntimeException(sprintf(
                'la prueba está cortada: se pidieron %d bytes en la posición %d de %d',
                $count,
                $this->offset,
                strlen($this->bytes),
            ));
        }

        $slice = substr($this->bytes, $this->offset, $count);
        $this->offset += $count;

        return $slice;
    }

    /** Entero base-128 en orden bajo primero, el bit alto de cada byte dice «sigue». */
    public function varuint(int $max = PHP_INT_MAX): int
    {
        $value = 0;
        $shift = 0;

        for ($i = 0; $i < 10; $i++) {
            $byte = ord($this->bytes(1));
            $value |= ($byte & 0x7f) << $shift;
            if (($byte & 0x80) === 0) {
                if ($value > $max) {
                    throw new RuntimeException(sprintf('entero fuera de rango en la prueba: %d > %d', $value, $max));
                }

                return $value;
            }
            $shift += 7;
        }

        throw new RuntimeException('entero de longitud variable mal formado (más de 10 bytes)');
    }

    /** Cadena con la longitud delante, también en varuint. */
    public function varbytes(int $max, int $min = 0): string
    {
        $count = $this->varuint($max);
        if ($count < $min) {
            throw new RuntimeException(sprintf('cadena demasiado corta en la prueba: %d < %d', $count, $min));
        }

        return $this->bytes($count);
    }

    public function assertEof(): void
    {
        if (! $this->eof()) {
            throw new RuntimeException(sprintf(
                'sobran %d bytes al final de la prueba: el fichero no es lo que dice ser',
                strlen($this->bytes) - $this->offset,
            ));
        }
    }
}
