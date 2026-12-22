<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Una marca de fichaje, tal como entra al registro.
 *
 * Sólo contiene datos que existen fuera de la base: los códigos estables del
 * trabajador y del centro de trabajo, no sus uuid. Es la condición para que el mismo
 * registro hashee igual en dos bases distintas.
 */
final class PunchRecord
{
    public const KINDS = ['in', 'out', 'meal_start', 'meal_end', 'break_start', 'break_end'];

    /**
     * Los orígenes que el documento canónico admite. `alternativo` es el cuarto (Disposición
     * Séptima fracción VI): la marca se tomó sin red —o en un fichero de contingencia— y entró
     * al libro después, con su hora original. No es un campo nuevo del canónico: es un valor
     * más del campo que ya existía, así que los hashes anteriores no cambian.
     */
    public const ORIGINS = ['web', 'terminal', 'api', 'alternativo'];

    public function __construct(
        public readonly string $uid,
        public readonly string $workerCode,
        public readonly string $siteCode,
        public readonly string $shiftDate,
        public readonly string $kind,
        public readonly DateTimeImmutable $occurredAt,
        public readonly string $origin,
        public readonly ?string $supersedesUid = null,
    ) {
        Uuid::assert($uid, 'punch.uid');
        self::assertCode($workerCode, 'worker_code');
        self::assertCode($siteCode, 'site_code');
        self::assertIsoDate($shiftDate);
        if (! in_array($kind, self::KINDS, true)) {
            throw new InvalidArgumentException('kind inválido: ' . $kind);
        }
        if (! in_array($origin, self::ORIGINS, true)) {
            throw new InvalidArgumentException('origin inválido: ' . $origin);
        }
        if ($supersedesUid !== null) {
            Uuid::assert($supersedesUid, 'supersedes_uid');
            if ($supersedesUid === $uid) {
                throw new InvalidArgumentException('Una marca no puede corregirse a sí misma');
            }
        }
    }

    /**
     * Códigos: ASCII imprimible sin espacios. Es una restricción de determinismo, no
     * de estilo: dos normalizaciones Unicode distintas del mismo texto darían dos hashes.
     */
    public static function assertCode(string $code, string $field): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,63}$/', $code) !== 1) {
            throw new InvalidArgumentException(sprintf(
                '%s inválido: "%s" (sólo [A-Za-z0-9._-], empezando por alfanumérico)',
                $field,
                $code,
            ));
        }
    }

    private static function assertIsoDate(string $date): void
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('shift_date inválida: ' . $date);
        }
    }
}
