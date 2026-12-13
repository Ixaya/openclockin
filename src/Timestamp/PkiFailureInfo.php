<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * PKIFailureInfo ::= BIT STRING, con las posiciones de bit de RFC 3161 §2.4.2.
 */
enum PkiFailureInfo: int
{
    case BadAlg = 0;
    case BadRequest = 2;
    case BadDataFormat = 5;
    case TimeNotAvailable = 14;
    case UnacceptedPolicy = 15;
    case UnacceptedExtension = 16;
    case AddInfoNotAvailable = 17;
    case SystemFailure = 25;

    public function label(): string
    {
        return match ($this) {
            self::BadAlg => 'badAlg',
            self::BadRequest => 'badRequest',
            self::BadDataFormat => 'badDataFormat',
            self::TimeNotAvailable => 'timeNotAvailable',
            self::UnacceptedPolicy => 'unacceptedPolicy',
            self::UnacceptedExtension => 'unacceptedExtension',
            self::AddInfoNotAvailable => 'addInfoNotAvailable',
            self::SystemFailure => 'systemFailure',
        };
    }

    /**
     * Posiciones de bit activas en un BIT STRING DER (contenido, incluido el octeto de bits no usados).
     *
     * @return list<int>
     */
    public static function bitPositions(string $bitStringContent): array
    {
        if ($bitStringContent === '') {
            throw new TimestampException('BIT STRING vacío');
        }

        $unused = ord($bitStringContent[0]);

        if ($unused > 7) {
            throw new TimestampException('BIT STRING con octetos no usados inválidos');
        }

        $bytes = substr($bitStringContent, 1);
        $positions = [];

        for ($index = 0, $n = strlen($bytes); $index < $n; $index++) {
            $byte = ord($bytes[$index]);

            for ($bit = 0; $bit < 8; $bit++) {
                if (($byte & (0x80 >> $bit)) !== 0) {
                    $positions[] = $index * 8 + $bit;
                }
            }
        }

        return $positions;
    }
}
