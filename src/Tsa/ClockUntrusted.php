<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tsa;

/**
 * Reloj de la TSA no fiable: no se puede afirmar que la hora que se va a firmar sea la
 * hora. Arrancar de todos modos sería emitir sellos con la hora que a esta máquina le
 * parece, que es exactamente el modo de fallo que esta compuerta existe para evitar.
 */
final class ClockUntrusted extends \RuntimeException
{
}
