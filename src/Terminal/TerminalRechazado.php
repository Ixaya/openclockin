<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use RuntimeException;

/**
 * El servidor contestó y dijo que no: el token del terminal no vale o el registro alternativo
 * no está configurado. Es distinto de `RedCaida` porque reintentar no arregla nada: hay que
 * tocar la configuración, y por eso no se queda la marca en la cola esperando un milagro
 * (se queda, pero se dice que el problema no es la red).
 */
final class TerminalRechazado extends RuntimeException
{
    public static function porque(string $detalle): self
    {
        return new self('el servidor rechazó la entrega del terminal: ' . $detalle);
    }
}
