<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Constancia de tiempo ya emitida por el PSC, lista para guardarse.
 *
 * Aquí no se construye el token: eso es el cliente RFC 3161 (otra pieza del producto).
 * Esta clase transporta lo que ese cliente devolvió, sin tocar los bytes.
 */
final class SealRecord
{
    public function __construct(
        public readonly string $punchUid,
        public readonly string $tokenDer,
        public readonly string $messageImprintHex,
        public readonly string $policyOid,
        public readonly string $serialNumber,
        public readonly DateTimeImmutable $genTime,
        public readonly ?string $tsaSubject = null,
    ) {
        Uuid::assert($punchUid, 'seal.punch_uid');
        if ($tokenDer === '') {
            throw new InvalidArgumentException('El token de tiempo está vacío');
        }
        if (preg_match('/^[0-9a-f]{64}$/', $messageImprintHex) !== 1) {
            throw new InvalidArgumentException('message_imprint debe ser un SHA-256 en hex minúsculas');
        }
        if (preg_match('/^[0-9]+(\.[0-9]+)+$/', $policyOid) !== 1) {
            throw new InvalidArgumentException('policy_oid inválido: ' . $policyOid);
        }
        if (preg_match('/^[0-9]+$/', $serialNumber) !== 1) {
            throw new InvalidArgumentException('serial_number debe ser un entero en decimal: ' . $serialNumber);
        }
    }
}
