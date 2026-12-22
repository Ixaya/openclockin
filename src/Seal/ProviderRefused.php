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
 * El registro de proveedores no permite lo que se le pide.
 *
 * Es distinto de un fallo de sellado: aquí no se ha hablado con nadie. Es una fila mal
 * formada, un secreto que no está, una activación sin conformidad o un proveedor de pruebas
 * en una instalación de producción. Siempre significa lo mismo: hay que arreglar la
 * configuración, no reintentar.
 */
final class ProviderRefused extends RuntimeException
{
}
