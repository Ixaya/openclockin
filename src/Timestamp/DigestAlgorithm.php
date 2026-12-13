<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Algoritmo de digestión con su OID de AlgorithmIdentifier.
 *
 * NOM-151 A.2.3 / A.1.2 remiten a los algoritmos que publique la Secretaría; SHA-256 es el
 * valor por omisión y el único que la v1 usa para producir evidencia.
 */
enum DigestAlgorithm: string
{
    case Sha1 = 'sha1';
    case Sha256 = 'sha256';
    case Sha384 = 'sha384';
    case Sha512 = 'sha512';

    public function oid(): string
    {
        return match ($this) {
            self::Sha1 => '1.3.14.3.2.26',
            self::Sha256 => '2.16.840.1.101.3.4.2.1',
            self::Sha384 => '2.16.840.1.101.3.4.2.2',
            self::Sha512 => '2.16.840.1.101.3.4.2.3',
        };
    }

    public function digestLength(): int
    {
        return strlen($this->hash(''));
    }

    /**
     * Huella binaria del contenido.
     */
    public function hash(string $data): string
    {
        $digest = hash($this->value, $data, true);

        if ($digest === false) {
            throw new TimestampException(sprintf('El algoritmo %s no está disponible en este PHP', $this->value));
        }

        return $digest;
    }

    public static function fromOid(string $oid): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->oid() === $oid) {
                return $case;
            }
        }

        return null;
    }

    public static function fromName(string $name): self
    {
        $case = self::tryFrom(strtolower($name));

        if ($case === null) {
            throw new TimestampException(sprintf('Algoritmo de digestión no soportado: "%s"', $name));
        }

        return $case;
    }

    /**
     * AlgorithmIdentifier ::= SEQUENCE { algorithm OID, parameters NULL } (RFC 5280 §4.1.1.2).
     */
    public function algorithmIdentifier(): string
    {
        return DerWriter::sequence(
            DerWriter::oid($this->oid()),
            DerWriter::null(),
        );
    }
}
