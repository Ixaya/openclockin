<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * TSTInfo ::= SEQUENCE {
 *   version INTEGER { v1(1) },
 *   policy TSAPolicyId,
 *   messageImprint MessageImprint,
 *   serialNumber INTEGER,
 *   genTime GeneralizedTime,
 *   accuracy Accuracy OPTIONAL, ordering BOOLEAN DEFAULT FALSE, nonce INTEGER OPTIONAL,
 *   tsa [0] GeneralName OPTIONAL, extensions [1] IMPLICIT Extensions OPTIONAL }
 *
 * RFC 3161 §2.4.2. Los cinco primeros campos son los que NOM-151 A.4.2 obliga a poder mostrar
 * por cada sello; las extensiones (A.7) se conservan sin interpretar.
 */
final class TstInfo
{
    public const VERSION = 1;

    /**
     * @param list<TstInfoExtension> $extensions
     */
    private function __construct(
        private readonly int $version,
        private readonly string $policy,
        private readonly MessageImprint $messageImprint,
        private readonly string $serialNumber,
        private readonly \DateTimeImmutable $genTime,
        private readonly array $extensions,
        private readonly string $raw,
    ) {
    }

    public static function fromDer(string $der): self
    {
        $reader = new DerReader($der);
        $sequence = $reader->readExpected(DerElement::TAG_SEQUENCE);

        if ($reader->hasMore()) {
            throw new TimestampException('Bytes sobrantes después del TSTInfo');
        }

        $fields = $sequence->children();

        if (count($fields) < 5) {
            throw new TimestampException('TSTInfo con menos de los cinco campos obligatorios');
        }

        $version = $fields[0]->unsignedInteger();

        if ($version !== self::VERSION) {
            throw new TimestampException(sprintf('Versión de TSTInfo no soportada: %d', $version));
        }

        $policy = $fields[1]->asOid();
        $messageImprint = MessageImprint::fromElement($fields[2]);

        if ($fields[3]->tag() !== DerElement::TAG_INTEGER) {
            throw new TimestampException('serialNumber debe ser INTEGER');
        }

        $serialNumber = self::binaryToDecimal(DerElement::magnitude($fields[3]->value()));
        $genTime = self::parseGeneralizedTime($fields[4]);
        $extensions = [];

        for ($i = 5, $n = count($fields); $i < $n; $i++) {
            $field = $fields[$i];

            if ($field->tag() === 0xA1) {
                foreach ($field->children() as $extensionElement) {
                    $extensions[] = TstInfoExtension::fromElement($extensionElement);
                }
            }
            // accuracy, ordering, nonce y tsa no se exponen en esta tarjeta: se ignoran sin romper.
        }

        return new self($version, $policy, $messageImprint, $serialNumber, $genTime, $extensions, $sequence->raw());
    }

    public function version(): int
    {
        return $this->version;
    }

    public function policy(): string
    {
        return $this->policy;
    }

    public function messageImprint(): MessageImprint
    {
        return $this->messageImprint;
    }

    /**
     * serialNumber como cadena decimal: puede no caber en un int de PHP.
     */
    public function serialNumber(): string
    {
        return $this->serialNumber;
    }

    public function genTime(): \DateTimeImmutable
    {
        return $this->genTime;
    }

    /**
     * @return list<TstInfoExtension>
     */
    public function extensions(): array
    {
        return $this->extensions;
    }

    public function extension(string $oid): ?TstInfoExtension
    {
        foreach ($this->extensions as $extension) {
            if ($extension->oid() === $oid) {
                return $extension;
            }
        }

        return null;
    }

    /**
     * DER del TSTInfo tal como venía encapsulado.
     */
    public function raw(): string
    {
        return $this->raw;
    }

    private static function parseGeneralizedTime(DerElement $element): \DateTimeImmutable
    {
        if ($element->tag() !== DerElement::TAG_GENERALIZED_TIME) {
            throw new TimestampException('genTime debe ser GeneralizedTime');
        }

        $value = $element->value();

        if (preg_match('/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})(\d{2})(?:[.,]\d+)?(Z|[+-]\d{4})$/', $value, $parts) !== 1) {
            throw new TimestampException(sprintf('genTime no interpretable: "%s"', $value));
        }

        $utc = new \DateTimeZone('UTC');
        $digits = $parts[1] . $parts[2] . $parts[3] . $parts[4] . $parts[5] . $parts[6];

        $time = $parts[7] === 'Z'
            ? \DateTimeImmutable::createFromFormat('YmdHis', $digits, $utc)
            : \DateTimeImmutable::createFromFormat('YmdHisO', $digits . $parts[7]);

        $errors = \DateTimeImmutable::getLastErrors();

        if (
            $time === false
            || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))
        ) {
            // PHP "arregla" fechas imposibles (30 de febrero -> 2 de marzo): eso sería otra hora.
            throw new TimestampException(sprintf('genTime inválido: "%s"', $value));
        }

        return $time->setTimezone($utc);
    }

    private static function binaryToDecimal(string $magnitude): string
    {
        $digits = '0';

        for ($i = 0, $n = strlen($magnitude); $i < $n; $i++) {
            $carry = ord($magnitude[$i]);
            $result = '';

            for ($j = strlen($digits) - 1; $j >= 0; $j--) {
                $current = (int) $digits[$j] * 256 + $carry;
                $result = (string) ($current % 10) . $result;
                $carry = intdiv($current, 10);
            }

            while ($carry > 0) {
                $result = (string) ($carry % 10) . $result;
                $carry = intdiv($carry, 10);
            }

            $digits = ltrim($result, '0');

            if ($digits === '') {
                $digits = '0';
            }
        }

        return $digits;
    }
}
