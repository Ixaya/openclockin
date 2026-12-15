<?php

declare(strict_types=1);

namespace OpenClockIn;

use RuntimeException;

/**
 * Un fichaje rechazado, con el motivo en un código corto que la interfaz ya traduce
 * (`/fichar?error=<motivo>`), igual que `LoginRejected` en la entrada.
 *
 * No es un fallo del programa: es el camino normal de quien pulsa cuando no puede fichar,
 * o de un formulario que llegó mal. Se lanza en vez de devolver un resultado vacío porque
 * el llamador está obligado a decidir qué contesta, y el tipo se lo recuerda.
 */
final class FichajeRechazado extends RuntimeException
{
    /** La cuenta no está enlazada a una persona que fiche (por ejemplo, un administrador). */
    public const WITHOUT_PERSON = 'sinpersona';

    /** La persona o el centro están dados de baja. */
    public const INACTIVE = 'inactiva';

    /** No hay centro de trabajo: ni lo dijo el formulario ni hay exactamente uno activo. */
    public const SITE_REQUIRED = 'centro';

    /** El centro que dijo el formulario no existe. */
    public const UNKNOWN_SITE = 'centro';

    /** La clave `_idem` no tiene la forma acordada: no protege de nada, así que no se acepta. */
    public const BAD_IDEM = 'idem';

    private function __construct(public readonly string $reason, string $detail)
    {
        parent::__construct(sprintf('fichaje rechazado (%s): %s', $reason, $detail));
    }

    public static function withoutPerson(string $accountCode): self
    {
        return new self(self::WITHOUT_PERSON, sprintf('la cuenta %s no representa a una persona que fiche', $accountCode));
    }

    public static function inactive(string $what): self
    {
        return new self(self::INACTIVE, $what . ' está dado de baja');
    }

    public static function siteRequired(): self
    {
        return new self(self::SITE_REQUIRED, 'no hay un único centro activo y el formulario no dijo cuál');
    }

    public static function unknownSite(string $code): self
    {
        return new self(self::UNKNOWN_SITE, sprintf('no existe el centro "%s"', $code));
    }

    public static function badIdem(): self
    {
        return new self(self::BAD_IDEM, 'la clave _idem no tiene la forma acordada');
    }
}
