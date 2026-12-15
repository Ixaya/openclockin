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
 * La configuración no permite sellar y hay que parar antes de arrancar.
 *
 * No es un fallo de una marca concreta: si esto salta, ninguna marca de esta instalación
 * puede recibir una constancia válida, así que el proceso sale con código distinto de 0 en
 * vez de llenar la cola de errores idénticos.
 */
final class TransportRefused extends RuntimeException
{
}
