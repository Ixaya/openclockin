<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Extension ::= SEQUENCE { extnID OBJECT IDENTIFIER, critical BOOLEAN DEFAULT FALSE,
 *                          extnValue OCTET STRING } (RFC 5280 §4.1).
 *
 * NOM-151 A.7 exige que las extensiones sean no críticas y que una desconocida no rompa la
 * lectura: por eso el valor se conserva como bytes, sin interpretarlo ni recodificarlo.
 */
final class TstInfoExtension
{
    public function __construct(
        private readonly string $oid,
        private readonly bool $critical,
        private readonly string $value,
        private readonly string $raw,
    ) {
    }

    public static function fromElement(DerElement $element): self
    {
        if ($element->tag() !== DerElement::TAG_SEQUENCE) {
            throw new TimestampException('Extension debe ser una SEQUENCE');
        }

        $fields = $element->children();

        if (count($fields) < 2 || count($fields) > 3) {
            throw new TimestampException('Extension debe tener dos o tres campos');
        }

        $oid = $fields[0]->asOid();
        $index = 1;
        $critical = false;

        if (count($fields) === 3) {
            if ($fields[1]->tag() !== DerElement::TAG_BOOLEAN) {
                throw new TimestampException('El segundo campo de Extension debe ser BOOLEAN');
            }

            $critical = $fields[1]->value() !== "\x00";
            $index = 2;
        }

        if ($fields[$index]->tag() !== DerElement::TAG_OCTET_STRING) {
            throw new TimestampException('extnValue debe ser OCTET STRING');
        }

        return new self($oid, $critical, $fields[$index]->value(), $element->raw());
    }

    public function oid(): string
    {
        return $this->oid;
    }

    public function isCritical(): bool
    {
        return $this->critical;
    }

    /**
     * Contenido de extnValue, tal cual vino del PSC.
     */
    public function value(): string
    {
        return $this->value;
    }

    public function valueHex(): string
    {
        return strtoupper(bin2hex($this->value));
    }

    /**
     * DER completo de la Extension, por si hay que reproducirla.
     */
    public function toDer(): string
    {
        $body = DerWriter::oid($this->oid);

        if ($this->critical) {
            $body .= DerWriter::boolean(true);
        }

        return DerWriter::sequence($body . DerWriter::octetString($this->value));
    }
}
