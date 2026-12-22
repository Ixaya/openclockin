<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use RuntimeException;

/** El terminal nunca se sincronizó: no hay referencia de la que partir. */
final class SinReferenciaDeReloj extends RuntimeException
{
}
