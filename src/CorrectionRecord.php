<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Corrección de una marca: quién, por qué, y sobre qué hash.
 *
 * No lleva el valor corregido: el valor corregido es otra marca (`replacesUid`).
 * `correctsHashHex` compromete el eslabón anterior; si mañana alguien cambia la marca
 * corregida, el hash de la corrección deja de cuadrar y la cadena lo delata.
 */
final class CorrectionRecord
{
    public function __construct(
        public readonly string $uid,
        public readonly string $correctsPunchUid,
        public readonly string $replacesPunchUid,
        public readonly string $correctsHashHex,
        public readonly string $author,
        public readonly string $reason,
        public readonly DateTimeImmutable $correctedAt,
    ) {
        Uuid::assert($uid, 'correction.uid');
        Uuid::assert($correctsPunchUid, 'correction.corrects_punch_uid');
        Uuid::assert($replacesPunchUid, 'correction.replaces_punch_uid');
        if ($correctsPunchUid === $replacesPunchUid) {
            throw new InvalidArgumentException('La marca sustituta no puede ser la corregida');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $correctsHashHex) !== 1) {
            throw new InvalidArgumentException('corrects_hash debe ser un SHA-256 en hex minúsculas');
        }
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,127}$/', $author) !== 1) {
            throw new InvalidArgumentException('author inválido: ' . $author);
        }
        $length = mb_strlen(trim($reason), 'UTF-8');
        if ($length < 3 || $length > 1000) {
            throw new InvalidArgumentException('El motivo de la corrección debe tener entre 3 y 1000 caracteres');
        }
    }
}
