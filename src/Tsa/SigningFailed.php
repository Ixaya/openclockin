<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

use RuntimeException;

/**
 * La TSA no pudo firmar.
 *
 * `permanent` distingue lo que no se arregla repitiendo la misma petición (la petición no
 * le gusta a openssl, o el directorio de la TSA está incompleto) de lo que sí puede
 * arreglarse solo (un fichero temporal que no se pudo crear, el disco lleno).
 */
final class SigningFailed extends RuntimeException
{
    public function __construct(string $message, public readonly bool $permanent = true)
    {
        parent::__construct($message);
    }
}
