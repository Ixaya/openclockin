<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Lector DER estricto.
 *
 * Rechaza lo que DER prohíbe y BER permite: longitud indefinida, longitudes no mínimas,
 * etiquetas de número alto y bytes sobrantes. Un PSC que emita BER no es conforme, así que
 * fallar aquí es lo correcto: preferimos un error explícito a una evidencia mal leída.
 */
final class DerReader
{
    private int $position;

    public function __construct(
        private readonly string $buffer,
        private readonly int $offset = 0,
        ?int $length = null,
    ) {
        $this->position = $offset;
        $this->end = $length === null ? strlen($buffer) : $offset + $length;

        if ($this->end > strlen($buffer) || $this->end < $offset) {
            throw new TimestampException('Longitud fuera del búfer');
        }
    }

    private readonly int $end;

    public function hasMore(): bool
    {
        return $this->position < $this->end;
    }

    public function remaining(): int
    {
        return $this->end - $this->position;
    }

    public function read(): DerElement
    {
        if (!$this->hasMore()) {
            throw new TimestampException('Fin del búfer: se esperaba otro elemento DER');
        }

        $start = $this->position;
        $tag = ord($this->buffer[$this->position++]);

        if (($tag & 0x1F) === 0x1F) {
            throw new TimestampException('Etiqueta de número alto no soportada (no aparece en RFC 3161)');
        }

        $length = $this->readLength();
        $available = $this->end - $this->position;

        if ($length > $available) {
            throw new TimestampException(sprintf(
                'Elemento truncado: se anuncian %d bytes y quedan %d',
                $length,
                $available,
            ));
        }

        $value = substr($this->buffer, $this->position, $length);
        $this->position += $length;

        return new DerElement($tag, $value, substr($this->buffer, $start, $this->position - $start));
    }

    public function readExpected(int $expectedTag): DerElement
    {
        $element = $this->read();

        if ($element->tag() !== $expectedTag) {
            throw new TimestampException(sprintf(
                'Se esperaba la etiqueta 0x%02X y llegó 0x%02X',
                $expectedTag,
                $element->tag(),
            ));
        }

        return $element;
    }

    /**
     * @return list<DerElement>
     */
    public function readAll(): array
    {
        $elements = [];

        while ($this->hasMore()) {
            $elements[] = $this->read();
        }

        return $elements;
    }

    private function readLength(): int
    {
        if (!$this->hasMore()) {
            throw new TimestampException('Falta el octeto de longitud');
        }

        $first = ord($this->buffer[$this->position++]);

        if ($first < 0x80) {
            return $first;
        }

        $octets = $first & 0x7F;

        if ($octets === 0) {
            throw new TimestampException('Longitud indefinida: prohibida en DER');
        }

        if ($octets > 4) {
            throw new TimestampException('Longitud DER más larga que 4 octetos');
        }

        if ($this->end - $this->position < $octets) {
            throw new TimestampException('Longitud truncada');
        }

        $length = 0;
        $raw = '';

        for ($i = 0; $i < $octets; $i++) {
            $byte = ord($this->buffer[$this->position++]);
            $raw .= chr($byte);
            $length = ($length << 8) | $byte;
        }

        if (ord($raw[0]) === 0x00) {
            throw new TimestampException('Longitud DER no mínima (octeto inicial cero)');
        }

        if ($length < 0x80) {
            throw new TimestampException('Longitud DER no mínima (forma larga innecesaria)');
        }

        return $length;
    }
}
