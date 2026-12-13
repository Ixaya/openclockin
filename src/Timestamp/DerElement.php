<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Un elemento TLV (tag / length / value) ya decodificado de una secuencia DER.
 *
 * Conserva los bytes crudos (`raw`) porque NOM-151 A.4.1 exige poder entregar el token
 * exactamente como lo emitió el PSC, sin recodificarlo.
 */
final class DerElement
{
    public const TAG_BOOLEAN = 0x01;
    public const TAG_INTEGER = 0x02;
    public const TAG_BIT_STRING = 0x03;
    public const TAG_OCTET_STRING = 0x04;
    public const TAG_NULL = 0x05;
    public const TAG_OID = 0x06;
    public const TAG_UTF8_STRING = 0x0C;
    public const TAG_SEQUENCE = 0x30;
    public const TAG_SET = 0x31;
    public const TAG_GENERALIZED_TIME = 0x18;

    public function __construct(
        private readonly int $tag,
        private readonly string $value,
        private readonly string $raw,
    ) {
    }

    public function tag(): int
    {
        return $this->tag;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function raw(): string
    {
        return $this->raw;
    }

    public function isConstructed(): bool
    {
        return ($this->tag & 0x20) === 0x20;
    }

    public function isContextSpecific(): bool
    {
        return ($this->tag & 0xC0) === 0x80;
    }

    /**
     * Número de etiqueta de un elemento de contexto ([0], [1], ...), o null si no lo es.
     */
    public function contextNumber(): ?int
    {
        return $this->isContextSpecific() ? ($this->tag & 0x1F) : null;
    }

    /**
     * Elementos contenidos cuando este elemento es construido (SEQUENCE, SET, [n] explícito).
     *
     * @return list<DerElement>
     */
    public function children(): array
    {
        if (!$this->isConstructed()) {
            throw new TimestampException(sprintf('El elemento 0x%02X no es construido', $this->tag));
        }

        return (new DerReader($this->value))->readAll();
    }

    /**
     * OBJECT IDENTIFIER en forma punteada.
     */
    public function asOid(): string
    {
        if ($this->tag !== self::TAG_OID) {
            throw new TimestampException(sprintf('Se esperaba OBJECT IDENTIFIER y llegó 0x%02X', $this->tag));
        }

        return Oid::decode($this->value);
    }

    /**
     * Contenido de un OCTET STRING (en DER nunca es construido).
     */
    public function asOctetString(): string
    {
        if ($this->tag !== self::TAG_OCTET_STRING) {
            throw new TimestampException(sprintf('Se esperaba OCTET STRING y llegó 0x%02X', $this->tag));
        }

        return $this->value;
    }

    /**
     * Valor de un INTEGER no negativo que quepa en un int de PHP.
     */
    public function unsignedInteger(): int
    {
        if ($this->tag !== self::TAG_INTEGER) {
            throw new TimestampException(sprintf('Se esperaba INTEGER y llegó 0x%02X', $this->tag));
        }

        $magnitude = self::magnitude($this->value);

        if (strlen($magnitude) > 8) {
            throw new TimestampException('El INTEGER no cabe en un int; use una cadena decimal');
        }

        $value = 0;
        for ($i = 0, $n = strlen($magnitude); $i < $n; $i++) {
            $value = ($value << 8) | ord($magnitude[$i]);
        }

        return $value;
    }

    /**
     * Magnitud big-endian de un INTEGER en complemento a dos, sin el cero de signo.
     */
    public static function magnitude(string $twosComplement): string
    {
        if ($twosComplement === '') {
            throw new TimestampException('INTEGER vacío');
        }

        if ((ord($twosComplement[0]) & 0x80) !== 0) {
            throw new TimestampException('Se esperaba un INTEGER no negativo');
        }

        $magnitude = ltrim($twosComplement, "\x00");

        return $magnitude === '' ? "\x00" : $magnitude;
    }
}
