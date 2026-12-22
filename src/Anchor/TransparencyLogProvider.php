<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use JsonException;
use OpenClockIn\CanonicalJson;
use OpenClockIn\Seal\SealingProvider;
use OpenClockIn\Seal\SealOutcome;
use OpenClockIn\Seal\TransportException;
use RuntimeException;

/**
 * Anclaje público en un registro de transparencia por HTTP.
 *
 * Es el segundo tipo de anclaje, y no es adorno: un registro de transparencia es un tercero
 * distinto del calendario de Bitcoin y de un PSC, así que encadenarlo con ellos es exactamente
 * la «defensa en profundidad» que se pidió. La prueba es una **prueba de inclusión** en un
 * árbol de merkle (RFC 6962), que se verifica sin red recalculando la raíz.
 *
 * El protocolo es el mínimo que hace falta y está escrito aquí porque no hay uno universal para
 * «anclar un hash suelto»: los registros de transparencia publicados (Rekor, los de CT) anclan
 * artefactos con su propia forma. Lo que sí es estándar es el árbol: hojas SHA-256(0x00‖dato) y
 * nodos SHA-256(0x01‖izq‖der). Un registro que hable este contrato sirve; el del demo lo habla.
 *
 *   POST <endpoint>/add   {"leaf": "<hex de 32 bytes>"}
 *   → {"index": n, "size": m, "leaf_hash": "<hex>", "root": "<hex>",
 *      "path": [{"side": "left|right", "hash": "<hex>"}], "signed_at": "<ISO 8601>"}
 *
 * Se manda la huella y nada más. Lo que el registro publica es un hash; ni el contenido del
 * documento ni el nombre de nadie viajan ni quedan escritos en el árbol.
 */
final class TransparencyLogProvider implements SealingProvider
{
    public function __construct(
        private readonly string $providerCode,
        private readonly string $endpoint,
        private readonly CalendarClient $client = new CalendarClient(),
    ) {
        if (trim($endpoint) === '') {
            throw new RuntimeException('un registro de transparencia necesita su endpoint');
        }
    }

    public function code(): string
    {
        return $this->providerCode;
    }

    public function kind(): string
    {
        return self::KIND_TRANSPARENCY_LOG;
    }

    public function level(): string
    {
        return SealLevel::PUBLIC_ANCHOR;
    }

    public function policyOid(): ?string
    {
        return null;
    }

    public function caChainPem(): ?string
    {
        return null;
    }

    public function endpoint(): string
    {
        return $this->endpoint;
    }

    public function seal(string $punchUid, string $recordHashHex, ?string $nonce = null): SealOutcome
    {
        $hash = strtolower($recordHashHex);
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return SealOutcome::review('el hash de la marca no es un SHA-256 en hex: "' . $recordHashHex . '"');
        }

        try {
            $response = $this->client->postJson(rtrim($this->endpoint, '/') . '/add', '{"leaf":"' . $hash . '"}');
        } catch (TransportException $e) {
            return $e->permanent ? SealOutcome::review($e->getMessage()) : SealOutcome::retry($e->getMessage());
        }

        try {
            $decoded = json_decode($response, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return SealOutcome::retry('el registro contestó algo que no es JSON: ' . $e->getMessage());
        }

        if (! is_array($decoded)) {
            return SealOutcome::retry('el registro contestó un JSON que no es un objeto');
        }

        $root = $decoded['root'] ?? null;
        $path = $decoded['path'] ?? null;
        $index = $decoded['index'] ?? null;
        $size = $decoded['size'] ?? null;
        $signedAt = $decoded['signed_at'] ?? null;

        if (! is_string($root) || ! is_array($path) || ! is_int($index) || ! is_int($size) || ! is_string($signedAt)) {
            return SealOutcome::retry('el registro no devolvió index, size, root, path y signed_at');
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(\.\d+)?Z$/', $signedAt) !== 1) {
            return SealOutcome::review('el registro no devolvió un instante ISO 8601 en UTC: «' . $signedAt . '»');
        }

        // Se comprueba su propia prueba antes de guardarla: un registro que devuelve una inclusión
        // que no cuadra no merece una fila en la evidencia.
        if (! MerkleProof::verify((string) hex2bin($hash), $path, $root)) {
            return SealOutcome::review(sprintf(
                'la prueba de inclusión del registro (%s) no cuadra con la raíz que él mismo publica',
                $this->endpoint,
            ));
        }

        $proof = CanonicalJson::encode([
            'format' => MerkleProof::FORMAT,
            'index' => $index,
            'size' => $size,
            'leaf' => $hash,
            'leaf_hash' => bin2hex(MerkleProof::leafHash((string) hex2bin($hash))),
            'log' => $this->endpoint,
            'path' => $path,
            'root' => strtolower($root),
            'signed_at' => $signedAt,
        ]);

        return SealOutcome::anchored(AnchorProof::confirmed(
            $this->providerCode,
            self::KIND_TRANSPARENCY_LOG,
            $hash,
            $proof,
            $signedAt,
            [],
            sprintf('incluida en el árbol del registro %s (%d de %d)', $this->endpoint, $index + 1, $size),
        ));
    }

    /** Una prueba de inclusión no se «mejora»: nace completa o no nace. */
    public function upgrade(string $proofBytes): ?AnchorProof
    {
        return null;
    }
}
