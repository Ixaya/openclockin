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
 * El árbol de merkle de un registro de transparencia, con las reglas de RFC 6962 §2.1.
 *
 * Hace falta para lo mismo que la cabecera de bloque en la cadena: que la prueba de inclusión
 * se pueda **recalcular** desde la hoja y comprobar contra la raíz que el registro publicó. Si
 * el recálculo no da la raíz, la prueba no se sostiene y se dice.
 *
 * La prueba viaja con el lado de cada hermano (`left`/`right`) escrito, en vez de dejar que el
 * verificador lo deduzca del índice y del tamaño de árbol: son los mismos bytes, y así la
 * verificación es una suma de hashes que se puede leer en voz alta.
 */
final class MerkleProof
{
    public const FORMAT = 'openclockin/transparency-log/v1';

    /** Hoja: SHA-256(0x00 || dato). */
    public static function leafHash(string $leaf): string
    {
        return hash('sha256', "\x00" . $leaf, true);
    }

    /** Nodo interior: SHA-256(0x01 || izquierda || derecha). */
    public static function node(string $left, string $right): string
    {
        return hash('sha256', "\x01" . $left . $right, true);
    }

    /**
     * La raíz de merkle de una lista de hojas (en binario).
     *
     * @param list<string> $leafHashes
     */
    public static function root(array $leafHashes): string
    {
        if ($leafHashes === []) {
            return hash('sha256', '', true);
        }

        if (count($leafHashes) === 1) {
            return $leafHashes[0];
        }

        // La mayor potencia de dos menor que n: así se parte el árbol, como manda RFC 6962.
        $split = 1;
        while ($split * 2 < count($leafHashes)) {
            $split *= 2;
        }

        return self::node(
            self::root(array_slice($leafHashes, 0, $split)),
            self::root(array_slice($leafHashes, $split)),
        );
    }

    /**
     * El camino desde la hoja `$index` hasta la raíz de `$leafHashes`.
     *
     * @param list<string> $leafHashes
     *
     * @return list<array{side: string, hash: string}>
     */
    public static function pathFor(array $leafHashes, int $index): array
    {
        if ($index < 0 || $index >= count($leafHashes)) {
            throw new RuntimeException('no hay hoja en la posición ' . $index);
        }

        $path = [];
        self::pathRecursive($leafHashes, $index, $path);

        return $path;
    }

    /**
     * ¿La hoja está incluida en la raíz? Se recalcula el camino y se compara.
     *
     * @param list<array{side: string, hash: string}> $path
     */
    public static function verify(string $leafRaw, array $path, string $rootHex): bool
    {
        $current = self::leafHash($leafRaw);

        foreach ($path as $step) {
            $sibling = @hex2bin((string) ($step['hash'] ?? ''));
            if ($sibling === false || strlen($sibling) !== 32) {
                return false;
            }

            $current = match ($step['side'] ?? '') {
                'left' => self::node($sibling, $current),
                'right' => self::node($current, $sibling),
                default => throw new RuntimeException('un paso de la prueba de inclusión no dice de qué lado va'),
            };
        }

        return hash_equals(strtolower($rootHex), bin2hex($current));
    }

    /**
     * @param list<string> $leafHashes
     * @param list<array{side: string, hash: string}> $path
     */
    private static function pathRecursive(array $leafHashes, int $index, array &$path): void
    {
        if (count($leafHashes) <= 1) {
            return;
        }

        $split = 1;
        while ($split * 2 < count($leafHashes)) {
            $split *= 2;
        }

        if ($index < $split) {
            // Primero el camino que ya está más cerca de la hoja: la prueba se recorre de la hoja
            // a la raíz, y en ese orden se guarda.
            self::pathRecursive(array_slice($leafHashes, 0, $split), $index, $path);
            $path[] = ['side' => 'right', 'hash' => bin2hex(self::root(array_slice($leafHashes, $split)))];

            return;
        }

        self::pathRecursive(array_slice($leafHashes, $split), $index - $split, $path);
        $path[] = ['side' => 'left', 'hash' => bin2hex(self::root(array_slice($leafHashes, 0, $split)))];
    }
}
