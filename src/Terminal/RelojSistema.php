<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use DateTimeImmutable;

/**
 * El reloj del propio aparato. Existe como interfaz por una razón muy concreta: un kiosko
 * con el reloj desviado es un caso normal (y la norma pide poder demostrarlo), y sin esta
 * costura no habría manera de reproducirlo en una prueba sin cambiar el reloj del servidor.
 */
interface RelojSistema
{
    public function ahora(): DateTimeImmutable;
}
