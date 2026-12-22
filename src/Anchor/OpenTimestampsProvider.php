<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use OpenClockIn\Seal\SealingProvider;
use OpenClockIn\Seal\SealOutcome;
use OpenClockIn\Seal\TransportException;
use RuntimeException;

/**
 * Anclaje público en la cadena de Bitcoin por OpenTimestamps.
 *
 * Misma interfaz que el conectador RFC 3161 (`SealingProvider`) y, a propósito, mismo método:
 * `seal()` recibe una huella y devuelve la prueba de que existía. Lo que cambia es qué es esa
 * prueba y qué se puede decir de ella, y eso lo declara la implementación: `kind()` es
 * `opentimestamps` y `level()` es `public_anchor`, nunca `psc_nom151`.
 *
 * **Se ancla la huella y nada más.** El cuerpo del POST son los 32 bytes del SHA-256 del
 * documento canónico; el formato de la prueba no tiene dónde llevar un nombre, un código de
 * trabajador o el contenido. Un cliente que quisiera publicar el contenido tendría que anclarlo
 * como documento, y eso es otra cosa que este producto no hace ni permite configurar.
 *
 * Dos estados, y la diferencia importa:
 *
 *  · **pendiente**: el calendario aceptó la huella y la agregará en un bloque. Acredita que se
 *    pidió el anclaje y cuándo, nada más; el calendario no ha firmado nada todavía.
 *  · **confirmada**: hay una atestación de bloque de Bitcoin. La prueba se verifica sin red
 *    contra la cabecera del bloque, que se guarda con ella (`bin/anchor-upgrade` la trae una
 *    vez). Sólo entonces el recibo dice desde cuándo existe el documento.
 */
final class OpenTimestampsProvider implements SealingProvider
{
    /** De dónde se traen las cabeceras de bloque, y sólo al mejorar una prueba. */
    public const DEFAULT_HEADER_SOURCE = 'https://blockstream.info/api';

    public function __construct(
        private readonly string $providerCode,
        private readonly string $calendarUrl,
        private readonly CalendarClient $client = new CalendarClient(),
        private readonly string $headerSource = self::DEFAULT_HEADER_SOURCE,
    ) {
        if (trim($calendarUrl) === '') {
            throw new RuntimeException('un proveedor de OpenTimestamps necesita la URL de su calendario');
        }
    }

    public function code(): string
    {
        return $this->providerCode;
    }

    public function kind(): string
    {
        return self::KIND_OPENTIMESTAMPS;
    }

    public function level(): string
    {
        return SealLevel::PUBLIC_ANCHOR;
    }

    /** Un calendario no sella con política de PSC: no hay OID que pedir. */
    public function policyOid(): ?string
    {
        return null;
    }

    /** No hay cadena de certificados: la prueba se sostiene en hashes, no en una firma X.509. */
    public function caChainPem(): ?string
    {
        return null;
    }

    public function calendarUrl(): string
    {
        return $this->calendarUrl;
    }

    /**
     * Manda la huella al calendario y devuelve la prueba. Lo normal es que salga **pendiente**:
     * el bloque llega después y lo confirma `upgrade()`.
     */
    public function seal(string $punchUid, string $recordHashHex, ?string $nonce = null): SealOutcome
    {
        $hash = strtolower($recordHashHex);
        if (preg_match('/^[0-9a-f]{64}$/', $hash) !== 1) {
            return SealOutcome::review('el hash de la marca no es un SHA-256 en hex: "' . $recordHashHex . '"');
        }

        $digest = (string) hex2bin($hash);

        try {
            $response = $this->client->submit($this->calendarUrl, $digest);
        } catch (TransportException $e) {
            return $e->permanent ? SealOutcome::review($e->getMessage()) : SealOutcome::retry($e->getMessage());
        }

        $proof = OtsProof::forDigest($digest);
        $merged = $proof->mergeResponse($hash, $response);

        if (! $merged || $proof->attestations() === []) {
            // Un calendario que contesta 200 con algo que no se puede pegar no es una prueba:
            // se reintenta y no se guarda nada. Ojo: la huella ya viajó, así que esto es un
            // anclaje que puede existir sin su prueba; se dice en el detalle.
            return SealOutcome::retry(sprintf(
                'el calendario %s contestó algo que no es una prueba para esta huella (la huella pudo quedar '
                . 'registrada: reintentar es correcto y duplicarla no hace daño)',
                $this->calendarUrl,
            ));
        }

        if (! $proof->anchors($digest)) {
            return SealOutcome::review('el calendario devolvió una prueba de otra huella: no se acepta');
        }

        return SealOutcome::anchored(AnchorProof::pending(
            $this->providerCode,
            self::KIND_OPENTIMESTAMPS,
            $hash,
            $proof->toBytes(),
            'pendiente: el calendario aceptó la huella y aún no hay bloque',
        ));
    }

    /**
     * Pregunta a los calendarios de la prueba si ya tienen un bloque, pega lo que traigan y, si
     * hay atestación de Bitcoin, trae la cabecera para que la verificación sea posible sin red.
     *
     * Devuelve `null` cuando no hay nada nuevo: la prueba sigue como estaba.
     *
     * @throws TransportException
     */
    public function upgrade(string $proofBytes): ?AnchorProof
    {
        $proof = OtsProof::parse($proofBytes);
        $hash = $proof->digestHex();
        $changed = false;

        foreach ($proof->pendingCommitments() as $pending) {
            try {
                $response = $this->client->fetch($pending['uri'], $pending['commitment']);
            } catch (TransportException $e) {
                // 404 y demás transitorios: el calendario todavía no lo tiene. No es un fallo.
                if ($e->permanent) {
                    throw $e;
                }

                continue;
            }

            if ($proof->mergeResponse($pending['commitment'], $response)) {
                $changed = true;
            }
        }

        if (! $proof->hasBitcoinAttestation()) {
            return $changed
                ? AnchorProof::pending($this->providerCode, self::KIND_OPENTIMESTAMPS, $hash, $proof->toBytes(), $this->pendingDetail($proof))
                : null;
        }

        $headers = [];
        $attestedAt = null;

        foreach ($proof->attestations() as $attestation) {
            if ($attestation['type'] !== 'bitcoin') {
                continue;
            }

            $height = (int) $attestation['height'];
            if (isset($headers[$height])) {
                continue;
            }

            $headerHex = $this->client->header($this->headerSource, $height);
            $parsed = OtsVerifier::header($headerHex, $height);
            $headers[$height] = $headerHex;
            $attestedAt ??= $parsed['time'];
        }

        return AnchorProof::confirmed(
            $this->providerCode,
            self::KIND_OPENTIMESTAMPS,
            $hash,
            $proof->toBytes(),
            (string) $attestedAt,
            $headers,
            sprintf('%d atestación(es) de Bitcoin; cabecera del bloque traída de %s', count($headers), $this->headerSource),
        );
    }

    private function pendingDetail(OtsProof $proof): string
    {
        $uris = [];
        foreach ($proof->pendingCommitments() as $pending) {
            $uris[] = $pending['uri'];
        }

        return sprintf('pendiente en %s; sin bloque todavía', implode(', ', array_unique($uris)));
    }
}
