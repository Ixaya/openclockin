<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use RuntimeException;

/**
 * Un intento de sellado que no llegó a buen puerto.
 *
 * `$permanent` separa las dos cosas que se manejan distinto en la cola: lo que se arregla
 * reintentando (el PSC no contesta, la red se cayó, el proxy devolvió una página de error)
 * de lo que no (la petición está mal, la política no es la que el PSC acepta). Lo primero
 * se reintenta con espera creciente; lo segundo se marca para que lo mire una persona.
 */
final class TransportException extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = false, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function transient(string $message, ?\Throwable $previous = null): self
    {
        return new self($message, false, $previous);
    }

    public static function permanent(string $message): self
    {
        return new self($message, true);
    }
}
