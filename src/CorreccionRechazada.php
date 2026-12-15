<?php

declare(strict_types=1);

namespace OpenClockIn;

use RuntimeException;

/**
 * Una corrección rechazada, con el motivo en un código corto que la pantalla traduce
 * (`/corregir-marca?error=<motivo>`), igual que `FichajeRechazado` y `LoginRejected`.
 *
 * No es un fallo del programa: es el camino normal de un formulario que llegó mal, o de
 * una marca que ya está corregida. Se lanza en vez de devolver un resultado vacío porque
 * el llamador está obligado a decidir qué contesta, y el tipo se lo recuerda.
 */
final class CorreccionRechazada extends RuntimeException
{
    /** El uid no es una marca de este libro. */
    public const UNKNOWN_MARK = 'marca';

    /** La marca ya tiene su corrección. Corregir el original otra vez rompería la cadena. */
    public const ALREADY_CORRECTED = 'yacorregida';

    /** El tipo de marca no es uno de los seis. */
    public const UNKNOWN_KIND = 'tipo';

    /** La hora corregida no tiene la forma HH:MM. */
    public const BAD_TIME = 'hora';

    /** El motivo falta, es demasiado corto o es demasiado largo. */
    public const BAD_REASON = 'motivo';

    private function __construct(public readonly string $reason, string $detail)
    {
        parent::__construct(sprintf('corrección rechazada (%s): %s', $reason, $detail));
    }

    public static function unknownMark(string $uid): self
    {
        return new self(self::UNKNOWN_MARK, sprintf('no existe la marca "%s"', $uid));
    }

    public static function alreadyCorrected(string $uid): self
    {
        return new self(
            self::ALREADY_CORRECTED,
            sprintf('la marca %s ya está corregida: se corrige el último eslabón de la cadena', $uid),
        );
    }

    public static function unknownKind(string $tipo): self
    {
        return new self(self::UNKNOWN_KIND, sprintf('tipo de marca desconocido: "%s"', $tipo));
    }

    public static function badTime(string $hora): self
    {
        return new self(self::BAD_TIME, sprintf('hora inválida: "%s" (se espera HH:MM)', $hora));
    }

    public static function badReason(string $detail): self
    {
        return new self(self::BAD_REASON, $detail);
    }
}
