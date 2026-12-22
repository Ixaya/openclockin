<?php

declare(strict_types=1);

namespace OpenClockIn\Terminal;

use RuntimeException;

/**
 * El terminal no puede hablar con el servidor: no es un error del programa, es la condición
 * normal para la que existe todo esto. Quien captura una marca la trata como «sin red»; quien
 * sincroniza la trata como «todavía no toca».
 */
final class RedCaida extends RuntimeException
{
    public static function porque(string $detalle): self
    {
        return new self('el terminal no alcanza el servidor: ' . $detalle);
    }
}
