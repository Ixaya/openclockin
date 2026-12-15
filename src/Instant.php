<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;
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

    /**
     * El reloj del servidor y el día de calendario de una zona, en una sola consulta.
     *
     * Los dos los decide PostgreSQL: `now()` para el instante y `AT TIME ZONE` para el
     * día. El reloj del proceso web no entra aquí, igual que no entra en una marca. El
     * día sale del calendario de la base y no del de PHP para que no haya dos verdades
     * si las dos copias de la base de zonas horarias no coinciden.
     *
     * @return array{instant: DateTimeImmutable, day: string}
     */
    public static function serverClock(PDO $pdo, string $timezone = 'UTC'): array
    {
        $statement = $pdo->prepare(
            'SELECT to_char(now() AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS ahora_utc,
                    to_char((now() AT TIME ZONE :zona)::date, \'YYYY-MM-DD\') AS dia'
        );
        $statement->execute([':zona' => $timezone]);
        $row = $statement->fetch();

        if ($row === false) {
            throw new RuntimeException('La base no contestó la hora del servidor');
        }

        return [
            'instant' => self::fromCanonical((string) $row['ahora_utc']),
            'day' => (string) $row['dia'],
        ];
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
