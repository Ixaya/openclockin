<?php

declare(strict_types=1);

namespace OpenClockIn\Alternativo;

use RuntimeException;

/**
 * Un evento alternativo que no puede entrar al libro.
 *
 * No es un duplicado (un duplicado no es un rechazo: se descarta y se cuenta), es un evento
 * que no se puede incorporar sin inventarse algo: una persona que no existe, un centro dado de
 * baja, un fichero sin firma válida.
 */
final class AlternativaRechazada extends RuntimeException
{
    public const PERSONA_DESCONOCIDA = 'persona';
    public const PERSONA_INACTIVA = 'persona_inactiva';
    public const CENTRO_DESCONOCIDO = 'centro';
    public const CENTRO_INACTIVO = 'centro_inactivo';
    public const SIN_FIRMA = 'sin_firma';
    public const FIRMA_INVALIDA = 'firma_invalida';
    public const FICHERO_ILEGIBLE = 'fichero';
    public const HORA_FUTURA = 'hora_futura';

    private function __construct(public readonly string $motivo, string $detalle)
    {
        parent::__construct(sprintf('evento alternativo rechazado (%s): %s', $motivo, $detalle));
    }

    public static function persona(string $code): self
    {
        return new self(self::PERSONA_DESCONOCIDA, sprintf('no existe la persona "%s"', $code));
    }

    public static function personaInactiva(string $code): self
    {
        return new self(self::PERSONA_INACTIVA, sprintf('la persona "%s" está dada de baja y no puede fichar', $code));
    }

    public static function centro(string $code): self
    {
        return new self(self::CENTRO_DESCONOCIDO, sprintf('no existe el centro "%s"', $code));
    }

    public static function centroInactivo(string $code): self
    {
        return new self(self::CENTRO_INACTIVO, sprintf('el centro "%s" está dado de baja', $code));
    }

    public static function sinFirma(): self
    {
        return new self(self::SIN_FIRMA, 'el fichero de contingencia no trae firma y hay un secreto configurado');
    }

    public static function firmaInvalida(): self
    {
        return new self(self::FIRMA_INVALIDA, 'la firma del fichero de contingencia no corresponde a su contenido');
    }

    public static function fichaAlgoritmo(string $alg): self
    {
        return new self(
            self::FIRMA_INVALIDA,
            sprintf('algoritmo de firma no admitido: "%s" (se admite %s)', $alg, FicheroContingencia::ALG),
        );
    }

    public static function fichero(string $detalle): self
    {
        return new self(self::FICHERO_ILEGIBLE, $detalle);
    }

    public static function horaFutura(string $evento, string $hora, string $referencia): self
    {
        return new self(
            self::HORA_FUTURA,
            sprintf('el evento %s declara %s, posterior al reloj de referencia %s', $evento, $hora, $referencia),
        );
    }
}
