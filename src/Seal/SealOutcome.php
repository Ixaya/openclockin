<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\SealRecord;

/**
 * Qué pasó con un intento de sellado, en los tres desenlaces que la cola entiende.
 *
 * Tres y no dos a propósito: «el PSC no contesta» y «el PSC dice que esta petición no la
 * va a aceptar nunca» se manejan distinto. Lo primero se reintenta solo; lo segundo se
 * queda esperando a una persona, porque reintentarlo cada treinta minutos para siempre no
 * arregla la política mal configurada y entierra el aviso entre los reintentos.
 */
final class SealOutcome
{
    private function __construct(
        public readonly string $kind,
        public readonly ?SealRecord $seal,
        public readonly string $detail,
    ) {
    }

    public static function sealed(SealRecord $seal): self
    {
        return new self('sealed', $seal, '');
    }

    /** Se reintenta: caída, tiempo agotado, respuesta que no se entiende, PSC «waiting». */
    public static function retry(string $detail): self
    {
        return new self('retry', null, $detail);
    }

    /** Necesita revisión humana: rechazo que no se arregla reintentando. */
    public static function review(string $detail): self
    {
        return new self('review', null, $detail);
    }

    public function isSealed(): bool
    {
        return $this->kind === 'sealed';
    }

    public function isRetry(): bool
    {
        return $this->kind === 'retry';
    }

    public function isReview(): bool
    {
        return $this->kind === 'review';
    }
}
