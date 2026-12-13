<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use RuntimeException;

/**
 * Instantes del registro: siempre UTC, siempre con seis decimales.
 *
 * El formato canónico es el del documento que se hashea, así que no se puede cambiar
 * sin cambiar `canon` (y con él todos los hashes): año-mes-día T hora:min:seg.micro Z.
 */
final class Instant
{
    public const CANON_FORMAT = 'Y-m-d\TH:i:s.u\Z';
    public const DB_FORMAT = 'Y-m-d H:i:s.u';

    public static function utc(DateTimeImmutable $instant): DateTimeImmutable
    {
        return $instant->setTimezone(new DateTimeZone('UTC'));
    }

    public static function now(): DateTimeImmutable
    {
        return self::utc(new DateTimeImmutable('now'));
    }

    public static function toCanonical(DateTimeImmutable $instant): string
    {
        return self::utc($instant)->format(self::CANON_FORMAT);
    }

    /** Valor listo para un INSERT en timestamptz, en UTC. */
    public static function toDb(DateTimeImmutable $instant): string
    {
        return self::utc($instant)->format(self::DB_FORMAT);
    }

    /**
     * Lee un timestamptz tal como lo devuelve PostgreSQL (con o sin fracción de segundo,
     * con cualquier desplazamiento de zona) y lo devuelve en UTC.
     */
    public static function fromPg(string $value): DateTimeImmutable
    {
        $normalized = trim($value);
        foreach (['Y-m-d H:i:s.uP', 'Y-m-d H:i:sP', 'Y-m-d H:i:s.u', 'Y-m-d H:i:s'] as $format) {
            $parsed = DateTimeImmutable::createFromFormat($format, $normalized);
            if ($parsed instanceof DateTimeImmutable) {
                return self::utc($parsed);
            }
        }

        try {
            return self::utc(new DateTimeImmutable($normalized));
        } catch (\Exception $e) {
            throw new RuntimeException('Instante no reconocido: ' . $value, 0, $e);
        }
    }

    /** Acepta el formato canónico (Z, seis decimales) y nada más. */
    public static function fromCanonical(string $value): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat(self::CANON_FORMAT, $value, new DateTimeZone('UTC'));
        if (! $parsed instanceof DateTimeImmutable) {
            throw new InvalidArgumentException('Instante canónico inválido: ' . $value);
        }

        return $parsed;
    }
}
