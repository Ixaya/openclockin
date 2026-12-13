<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * PKIStatus ::= INTEGER { granted(0), grantedWithMods(1), rejection(2), waiting(3),
 *                         revocationWarning(4), revocationNotification(5) }
 * (RFC 3161 §2.4.2).
 */
enum PkiStatus: int
{
    case Granted = 0;
    case GrantedWithMods = 1;
    case Rejection = 2;
    case Waiting = 3;
    case RevocationWarning = 4;
    case RevocationNotification = 5;

    public static function fromInt(int $value): self
    {
        $case = self::tryFrom($value);

        if ($case === null) {
            throw new TimestampException(sprintf('PKIStatus desconocido: %d', $value));
        }

        return $case;
    }

    /**
     * Un sello utilizable: el PSC concedió la solicitud, con o sin modificaciones.
     */
    public function isGranted(): bool
    {
        return $this === self::Granted || $this === self::GrantedWithMods;
    }

    public function label(): string
    {
        return match ($this) {
            self::Granted => 'granted',
            self::GrantedWithMods => 'grantedWithMods',
            self::Rejection => 'rejection',
            self::Waiting => 'waiting',
            self::RevocationWarning => 'revocationWarning',
            self::RevocationNotification => 'revocationNotification',
        };
    }
}
