<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;

/**
 * Los seis tipos de marca con sus dos nombres.
 *
 * La interfaz dice `entrada`, `salida`, `comida_inicio`… y el libro guarda `in`, `out`,
 * `meal_start`… porque el documento canónico v1 está cerrado con esos nombres
 * (docs/EVIDENCE.md §3): cambiarlos cambiaría el hash de todas las marcas, incluidas las
 * ya emitidas. La traducción vive en un solo sitio para que no haya dos tablas que se
 * desincronicen, y se usa en los dos sentidos: al escribir (`POST /fichar`) y al leer
 * (`GET /api/estado`).
 *
 * Los textos de `ETIQUETA` son los que ya pinta la interfaz; aquí sólo viajan, no se
 * inventan.
 */
final class TipoMarca
{
    /** El nombre del libro para el `tipo` de la interfaz. */
    public const LEDGER = [
        'entrada' => 'in',
        'salida' => 'out',
        'comida_inicio' => 'meal_start',
        'comida_fin' => 'meal_end',
        'pausa_inicio' => 'break_start',
        'pausa_fin' => 'break_end',
    ];

    /** El nombre de la interfaz para el `kind` del libro. */
    public const INTERFAZ = [
        'in' => 'entrada',
        'out' => 'salida',
        'meal_start' => 'comida_inicio',
        'meal_end' => 'comida_fin',
        'break_start' => 'pausa_inicio',
        'break_end' => 'pausa_fin',
    ];

    public const ETIQUETA = [
        'entrada' => 'entrada',
        'salida' => 'salida',
        'comida_inicio' => 'inicio de comida',
        'comida_fin' => 'fin de comida',
        'pausa_inicio' => 'inicio de pausa',
        'pausa_fin' => 'fin de pausa',
    ];

    /** Devuelve el `kind` del libro, o null si ese tipo no existe. */
    public static function kindOf(string $tipo): ?string
    {
        return self::LEDGER[$tipo] ?? null;
    }

    public static function tipoOf(string $kind): string
    {
        return self::INTERFAZ[$kind]
            ?? throw new InvalidArgumentException('kind desconocido: ' . $kind);
    }

    public static function etiqueta(string $tipo): string
    {
        return self::ETIQUETA[$tipo] ?? $tipo;
    }
}
