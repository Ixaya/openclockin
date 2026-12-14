<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;

/**
 * JSON canónico: la representación exacta que se hashea.
 *
 * Reglas (ver docs/EVIDENCE.md, que es la especificación que se cita):
 *   - claves ordenadas por bytes ascendentes, en todos los niveles;
 *   - sin espacios ni saltos de línea;
 *   - UTF-8, con todo lo no ASCII escapado (\uXXXX), para que los bytes no dependan
 *     del codificador ni de la plataforma;
 *   - sin números de coma flotante: un float formateado distinto produce otro hash.
 */
final class CanonicalJson
{
    /** @param array<string, mixed> $document */
    public static function encode(array $document): string
    {
        return json_encode(
            self::sortKeys($document),
            JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * Devuelve true si $text es exactamente la forma canónica de su propio contenido.
     * Sirve para detectar documentos guardados con un codificador distinto.
     */
    public static function isCanonical(string $text): bool
    {
        try {
            $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return false;
        }
        if (! is_array($decoded)) {
            return false;
        }

        return self::encode($decoded) === $text;
    }

    /** @param array<string, mixed> $document */
    private static function sortKeys(array $document): array
    {
        $sorted = [];
        $keys = array_keys($document);
        $keys = array_map(static fn (int|string $k): string => (string) $k, $keys);
        usort($keys, static fn (string $a, string $b): int => strcmp($a, $b));

        foreach ($keys as $key) {
            $value = $document[$key];
            if (is_array($value)) {
                $value = self::sortKeys($value);
            } elseif (is_float($value)) {
                throw new InvalidArgumentException(
                    sprintf('El documento canónico no admite floats (clave "%s")', $key),
                );
            }
            $sorted[$key] = $value;
        }

        return $sorted;
    }
}
