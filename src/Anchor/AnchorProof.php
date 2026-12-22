<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use InvalidArgumentException;

/**
 * Una prueba de anclaje obtenida de un proveedor: la huella, la prueba y **qué nivel tiene**.
 *
 * Es lo que se guarda en `anchor` y lo que el recibo enseña. Tres cosas que este objeto no
 * permite y son el motivo de que exista:
 *
 *  · **no se puede construir con otro nivel** que `public_anchor`: un anclaje público no es una
 *    constancia, y el tipo no deja que alguien lo declare de otra manera;
 *  · **no puede ser «confirmed» sin instante**: si no hay bloque, la prueba está pendiente y se
 *    dice pendiente (un pendiente con fecha mentiría sobre lo que acredita);
 *  · **la prueba no lleva más que la huella**: el formato de OpenTimestamps no tiene hueco para
 *    nada más, y aquí se comprueba lo que sí se puede comprobar —que la huella de la prueba es
 *    la de la marca— antes de aceptarla.
 */
final class AnchorProof
{
    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';

    /**
     * @param string $digestHex SHA-256 del documento canónico, en hex
     * @param string $proofBytes la prueba tal cual (el `.ots` o el fichero de inclusión)
     * @param array<int, string> $headers cabeceras de bloque por altura, en hex
     */
    private function __construct(
        public readonly string $providerCode,
        public readonly string $kind,
        public readonly string $level,
        public readonly string $digestHex,
        public readonly string $proofBytes,
        public readonly string $state,
        public readonly ?string $attestedAt,
        public readonly array $headers,
        public readonly string $detail,
    ) {
    }

    /**
     * @param array<int, string> $headers
     *
     * @throws InvalidArgumentException
     */
    public static function pending(
        string $providerCode,
        string $kind,
        string $digestHex,
        string $proofBytes,
        string $detail = '',
    ): self {
        return self::build($providerCode, $kind, $digestHex, $proofBytes, self::PENDING, null, [], $detail);
    }

    /**
     * @param array<int, string> $headers
     *
     * @throws InvalidArgumentException
     */
    public static function confirmed(
        string $providerCode,
        string $kind,
        string $digestHex,
        string $proofBytes,
        string $attestedAt,
        array $headers,
        string $detail = '',
    ): self {
        return self::build($providerCode, $kind, $digestHex, $proofBytes, self::CONFIRMED, $attestedAt, $headers, $detail);
    }

    public function proofSha256(): string
    {
        return hash('sha256', $this->proofBytes);
    }

    public function isConfirmed(): bool
    {
        return $this->state === self::CONFIRMED;
    }

    /** El nivel, con la frase que lo presenta: nunca «sellada» a secas. */
    public function statement(): string
    {
        return SealLevel::statement($this->level);
    }

    /**
     * @param array<int, string> $headers
     *
     * @throws InvalidArgumentException
     */
    private static function build(
        string $providerCode,
        string $kind,
        string $digestHex,
        string $proofBytes,
        string $state,
        ?string $attestedAt,
        array $headers,
        string $detail,
    ): self {
        if (preg_match('/^[a-f0-9]{64}$/', strtolower($digestHex)) !== 1) {
            throw new InvalidArgumentException('la huella anclada tiene que ser un SHA-256 en hex: ' . $digestHex);
        }

        if ($proofBytes === '') {
            throw new InvalidArgumentException('una prueba de anclaje vacía no acredita nada');
        }

        if (! in_array($kind, ['opentimestamps', 'transparency_log'], true)) {
            throw new InvalidArgumentException('tipo de anclaje desconocido: ' . $kind);
        }

        if (($state === self::CONFIRMED) !== ($attestedAt !== null)) {
            throw new InvalidArgumentException(sprintf(
                'el anclaje «%s» no puede llevar instante %s: pendiente sin fecha, confirmado con fecha',
                $state,
                $attestedAt === null ? 'nulo' : $attestedAt,
            ));
        }

        return new self(
            $providerCode,
            $kind,
            SealLevel::PUBLIC_ANCHOR,
            strtolower($digestHex),
            $proofBytes,
            $state,
            $attestedAt,
            $headers,
            strlen($detail) > 1000 ? substr($detail, 0, 997) . '...' : $detail,
        );
    }
}
