<?php

declare(strict_types=1);

namespace OpenClockIn;

/**
 * Quién está haciendo la petición, según la base y no según la cookie.
 *
 * La cookie sólo dice qué sesión es; el rol, el código de acceso y la persona a la que
 * representa se leen de `account` en cada petición. Así, desactivar a alguien surte
 * efecto en su siguiente clic y no cuando caduque su cookie.
 */
final class Actor
{
    public function __construct(
        public readonly string $accountUid,
        public readonly string $code,
        public readonly Role $role,
        public readonly ?string $workerCode,
    ) {
    }

    public function canAdminister(): bool
    {
        return $this->role->canAdminister();
    }

    /** ¿Puede leer las marcas de este código de trabajador? */
    public function mayReadPunchesOf(string $workerCode): bool
    {
        if ($this->role->mayReadOthersPunches()) {
            return true;
        }

        return $this->workerCode === $workerCode;
    }

    /**
     * ¿Puede corregir marcas? Es el rol, no el formulario: un `POST` no puede ascender a
     * nadie, y la pantalla no decide esto por su cuenta.
     */
    public function mayCorrectPunches(): bool
    {
        return $this->role->mayCorrectPunches();
    }
}
