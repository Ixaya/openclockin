<?php

declare(strict_types=1);

namespace OpenClockIn;

use RuntimeException;

/**
 * La petición está autenticada pero no autorizada. La capa HTTP la traduce a 403; nunca
 * a un mensaje que diga si el dato existe.
 */
final class AccessDenied extends RuntimeException
{
    public static function because(string $reason): self
    {
        return new self($reason);
    }
}
