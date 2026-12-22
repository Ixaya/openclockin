<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Anchor\AnchorProof;
use OpenClockIn\SealRecord;

/**
 * Qué pasó con un intento de sellado, en los desenlaces que la cola entiende.
 *
 * Tres desenlaces que no son dos a propósito: «el proveedor no contesta» y «el proveedor dice
 * que esta petición no la va a aceptar nunca» se manejan distinto. Lo primero se reintenta
 * solo; lo segundo se queda esperando a una persona, porque reintentarlo cada treinta minutos
 * para siempre no arregla la política mal configurada y entierra el aviso entre los reintentos.
 *
 * Y un cuarto, desde la pieza del anclaje público: `anchored`. Un anclaje no es un sello —no es
 * una constancia de un PSC— así que no comparte el camino de `seal()` ni la tabla: viaja con su
 * nivel y su estado, y la cola lo guarda en `anchor`.
 */
final class SealOutcome
{
    private function __construct(
        public readonly string $kind,
        public readonly ?SealRecord $seal,
        public readonly string $detail,
        public readonly ?AnchorProof $anchor = null,
    ) {
    }

    public static function sealed(SealRecord $seal): self
    {
        return new self('sealed', $seal, '');
    }

    /**
     * Un anclaje público obtenido. No es un sello y no se guarda en `seal`: va a `anchor`, con
     * su nivel y su estado (pendiente mientras no haya bloque que lo respalde).
     */
    public static function anchored(AnchorProof $anchor): self
    {
        return new self('anchored', null, $anchor->detail, $anchor);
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

    public function isAnchored(): bool
    {
        return $this->kind === 'anchored' && $this->anchor instanceof AnchorProof;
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
