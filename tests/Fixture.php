<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tests;

/**
 * Acceso a los vectores DER versionados en fixtures/.
 */
final class Fixture
{
    public static function path(string $name): string
    {
        $path = dirname(__DIR__) . '/fixtures/' . $name;

        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('Falta el fixture %s; ejecute composer fixtures', $path));
        }

        return $path;
    }

    public static function contents(string $name): string
    {
        $contents = file_get_contents(self::path($name));

        if ($contents === false) {
            throw new \RuntimeException(sprintf('No pude leer el fixture %s', $name));
        }

        return $contents;
    }

    public static function hex(string $name): string
    {
        return strtoupper(bin2hex(self::contents($name)));
    }
}
