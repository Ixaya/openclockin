<?php

declare(strict_types=1);

namespace OpenClockIn;

use RuntimeException;

/**
 * Un acceso rechazado, con el motivo en un código corto que la interfaz ya sabe traducir
 * (`/entrar?error=<motivo>`).
 *
 * No es un error del programa: es el camino normal de quien se equivoca de contraseña.
 * Se lanza en vez de devolver un resultado vacío porque el llamador está obligado a
 * decidir qué hace con cada caso, y el tipo lo recuerda.
 */
final class LoginRejected extends RuntimeException
{
    public const CREDENTIALS = 'credenciales';
    public const LOCKED = 'bloqueo';
    public const INACTIVE = 'inactiva';

    private function __construct(public readonly string $reason)
    {
        parent::__construct('acceso rechazado: ' . $reason);
    }

    public static function credentials(): self
    {
        return new self(self::CREDENTIALS);
    }

    public static function locked(): self
    {
        return new self(self::LOCKED);
    }

    public static function inactive(): self
    {
        return new self(self::INACTIVE);
    }
}
