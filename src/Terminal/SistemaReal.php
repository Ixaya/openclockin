<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use DateTimeImmutable;
use OpenClockIn\Instant;

/** El reloj del aparato de verdad. */
final class SistemaReal implements RelojSistema
{
    public function ahora(): DateTimeImmutable
    {
        return Instant::now();
    }
}
