<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * Cualquier fallo al construir o interpretar una estructura de sellado de tiempo:
 * DER malformado, OID no canónico, huella de longitud incorrecta, respuesta sin token.
 */
final class TimestampException extends \RuntimeException
{
}
