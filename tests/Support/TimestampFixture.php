<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use RuntimeException;

/**
 * Tokens de sello de tiempo de fixture (TSA local, ver scripts/make-fixtures.sh).
 *
 * La marca de fixture es fija: su hash es el que comprometen los tokens, y por eso el
 * test puede recorrer la cadena marca → hash → sello de verdad, sin PSC.
 */
final class TimestampFixture
{
    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/fixtures/local-tsa';
    }

    /** @return array<string, mixed> */
    public static function expected(): array
    {
        $path = self::directory() . '/expected.json';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('No se pudo leer ' . $path);
        }
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    public static function punchToken(): string
    {
        return self::bytes((string) self::expected()['seal']['token']);
    }

    public static function refreshToken(): string
    {
        return self::bytes((string) self::expected()['refresh']['token']);
    }

    public static function caFile(): string
    {
        return self::directory() . '/' . (string) self::expected()['seal']['tsa_cert'];
    }

    public static function recordHashHex(): string
    {
        return (string) self::expected()['record_hash'];
    }

    private static function bytes(string $file): string
    {
        $path = self::directory() . '/' . $file;
        $bytes = file_get_contents($path);
        if ($bytes === false || $bytes === '') {
            throw new RuntimeException('Fixture de token ilegible: ' . $path);
        }

        return $bytes;
    }
}
