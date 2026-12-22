<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use DateTimeImmutable;
use OpenClockIn\Instant;

/**
 * Un reloj de aparato **desviado** a propósito.
 *
 * Sólo se usa para probar y para demostrar: reproduce un kiosko cuyo reloj va adelantado o
 * atrasado N segundos. Es la costura que permite comprobar que el desvío queda registrado y
 * se declara en el registro exportado, sin tocar el reloj del servidor ni el del host.
 */
final class SistemaDesfasado implements RelojSistema
{
    public function __construct(private readonly int $desfaseSegundos = 0)
    {
    }

    public function ahora(): DateTimeImmutable
    {
        return Instant::now()->modify(sprintf('%+d seconds', $this->desfaseSegundos));
    }
}
