<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;

/**
 * Los tres roles de la v1.
 *
 * El rol vive en la base y no lo decide el formulario: si un POST pudiera declararlo,
 * cualquiera se ascendería cambiando un campo oculto.
 */
enum Role: string
{
    case Worker = 'worker';
    case Supervisor = 'supervisor';
    case Admin = 'admin';

    public static function parse(string $value): self
    {
        return self::tryFrom($value)
            ?? throw new InvalidArgumentException(sprintf(
                'Rol desconocido: "%s" (worker, supervisor o admin)',
                $value,
            ));
    }

    /** Alta de personas y centros, y restablecer contraseñas: sólo el administrador. */
    public function canAdminister(): bool
    {
        return $this === self::Admin;
    }

    /**
     * Un trabajador sólo ve sus marcas. Supervisor y administrador ven las de otros,
     * porque supervisar es mirar el registro de alguien más.
     */
    public function mayReadOthersPunches(): bool
    {
        return $this !== self::Worker;
    }

    /**
     * Corregir una marca es acto de supervisión: no lo hace quien ficha. El rol se lee de
     * la base en cada petición, así que quitarlo surte efecto en el clic siguiente.
     */
    public function mayCorrectPunches(): bool
    {
        return $this !== self::Worker;
    }
}
