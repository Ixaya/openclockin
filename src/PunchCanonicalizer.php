<?php

declare(strict_types=1);

namespace OpenClockIn;

/**
 * Documento canónico del registro. Especificación completa en docs/EVIDENCE.md.
 *
 * Lo que entra y lo que no:
 *   - entra lo que existe fuera de la base de datos: uid de la marca (generado por la
 *     aplicación, no por una secuencia), códigos de trabajador y centro, tipo, instante,
 *     origen y, si es una corrección, la marca corregida;
 *   - no entra nada dependiente de la base: ni el id interno, ni el uuid del trabajador,
 *     ni la fecha de inserción, ni el número de transacción.
 *
 * `canon` es la versión del formato. Si cambia una coma, cambia `canon` y los hashes
 * viejos siguen siendo verificables con la versión vieja. Eso es lo que permite
 * recalcular un hash años después.
 */
final class PunchCanonicalizer
{
    public const PUNCH_SCHEMA = 'openclockin/punch/v1';
    public const CORRECTION_SCHEMA = 'openclockin/correction/v1';

    public function punchDocument(PunchRecord $record): array
    {
        return [
            'canon' => self::PUNCH_SCHEMA,
            'kind' => $record->kind,
            'occurred_at' => Instant::toCanonical($record->occurredAt),
            'origin' => $record->origin,
            'punch_uid' => $record->uid,
            'shift_date' => $record->shiftDate,
            'site_code' => $record->siteCode,
            'supersedes' => $record->supersedesUid,
            'worker_code' => $record->workerCode,
        ];
    }

    public function punch(PunchRecord $record): string
    {
        return CanonicalJson::encode($this->punchDocument($record));
    }

    public function correctionDocument(CorrectionRecord $record): array
    {
        return [
            'author' => $record->author,
            'canon' => self::CORRECTION_SCHEMA,
            'corrected_at' => Instant::toCanonical($record->correctedAt),
            'correction_uid' => $record->uid,
            'reason' => $record->reason,
            'replaces_punch_uid' => $record->replacesPunchUid,
            'supersedes_hash' => $record->correctsHashHex,
            'supersedes_punch_uid' => $record->correctsPunchUid,
        ];
    }

    public function correction(CorrectionRecord $record): string
    {
        return CanonicalJson::encode($this->correctionDocument($record));
    }
}
