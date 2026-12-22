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
 * Se pidió exponer la TSA fuera de la propia máquina sin la credencial que lo hace
 * aceptable. Es un error de configuración, no un aviso: no hay forma segura de seguir.
 */
final class UnsafeExposure extends RuntimeException
{
}
