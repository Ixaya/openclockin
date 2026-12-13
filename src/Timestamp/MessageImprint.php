<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * MessageImprint ::= SEQUENCE { hashAlgorithm AlgorithmIdentifier, hashedMessage OCTET STRING }
 * (RFC 3161 §2.4.1). Es lo único del contenido del trabajador que sale del servidor
 * (NOM-151 A.2.2 y A.2.4): el PSC recibe la huella, nunca el dato.
 */
final class MessageImprint
{
    private function __construct(
        private readonly string $algorithmOid,
        private readonly string $hashedMessage,
    ) {
    }

    public static function forDigest(DigestAlgorithm $algorithm, string $hashedMessage): self
    {
        $imprint = new self($algorithm->oid(), $hashedMessage);
        $imprint->assertDigestLength($algorithm);

        return $imprint;
    }

    public static function fromElement(DerElement $element): self
    {
        if ($element->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('MessageImprint debe ser una SEQUENCE');
        }

        $fields = $element->children();

        if (count($fields) !== 2) {
            throw new TimestampException('MessageImprint debe tener exactamente dos campos');
        }

        $algorithmIdentifier = $fields[0];

        if ($algorithmIdentifier->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('hashAlgorithm debe ser un AlgorithmIdentifier (SEQUENCE)');
        }

        $algorithmFields = $algorithmIdentifier->children();

        if ($algorithmFields === []) {
            throw new TimestampException('AlgorithmIdentifier vacío');
        }

        $algorithmOid = $algorithmFields[0]->asOid();
        $hashedMessage = $fields[1]->asOctetString();
        $imprint = new self($algorithmOid, $hashedMessage);
        $algorithm = DigestAlgorithm::fromOid($algorithmOid);

        if ($algorithm !== null) {
            $imprint->assertDigestLength($algorithm);
        }

        return $imprint;
    }

    public function algorithmOid(): string
    {
        return $this->algorithmOid;
    }

    public function algorithm(): ?DigestAlgorithm
    {
        return DigestAlgorithm::fromOid($this->algorithmOid);
    }

    public function hashedMessage(): string
    {
        return $this->hashedMessage;
    }

    public function hashedMessageHex(): string
    {
        return strtoupper(bin2hex($this->hashedMessage));
    }

    public function toDer(): string
    {
        $algorithm = DigestAlgorithm::fromOid($this->algorithmOid);

        $algorithmIdentifier = $algorithm !== null
            ? $algorithm->algorithmIdentifier()
            : DerWriter::sequence(DerWriter::oid($this->algorithmOid));

        return DerWriter::sequence(
            $algorithmIdentifier,
            DerWriter::octetString($this->hashedMessage),
        );
    }

    private function assertDigestLength(DigestAlgorithm $algorithm): void
    {
        $expected = $algorithm->digestLength();
        $actual = strlen($this->hashedMessage);

        if ($actual !== $expected) {
            throw new TimestampException(sprintf(
                'La huella de %s debe medir %d bytes y mide %d',
                $algorithm->value,
                $expected,
                $actual,
            ));
        }
    }
}
