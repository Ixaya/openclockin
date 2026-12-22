<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Anchor\SealLevel;
use OpenClockIn\OpensslTimestamp;
use OpenClockIn\SealRecord;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\PkiFailureInfo;
use OpenClockIn\Timestamp\PkiStatus;
use OpenClockIn\Timestamp\TimeStampRequest;
use OpenClockIn\Timestamp\TimeStampResponse;
use OpenClockIn\Timestamp\TimestampException;

/**
 * Un intento de sello: pide el token, lo comprueba contra la marca y lo traduce a un
 * desenlace que la cola pueda entender.
 *
 * **Es la implementación RFC 3161 genérica del producto.** Los doce PSC acreditados en
 * México hablan este mismo protocolo, así que no hay doce clientes: hay uno y doce filas en
 * `sealing_provider` (que es lo que dice el endpoint, la política y la cadena). El código del
 * proveedor y su cadena se copian a cada constancia emitida, para que un sello se siga
 * verificando con la cadena de quien lo emitió aunque mañana se selle con otro.
 *
 * Lo que **no** hace: fiarse del PSC. Un `granted` sólo se convierte en constancia si
 *   · la huella del token es exactamente el `record_hash` de la marca,
 *   · el algoritmo es SHA-256 (el único que la v1 produce),
 *   · el nonce es el que mandamos (la respuesta contesta a *esta* petición),
 *   · y, si hay cadena del proveedor, `openssl` acepta la firma.
 *
 * Lo que sí hace, y es la parte que se pidió: un `rejection` **no** es un error fatal de la
 * marca. Un PSC que dice «ahora no» deja la marca en cola para volver a intentarlo, y sólo
 * se manda a revisión humana cuando el rechazo es de los que no cambian reintentando
 * (política, algoritmo, formato) o cuando el token no compromete la huella que se le pidió.
 */
final class SealClient implements SealingProvider
{
    /** Tres días de espera entre intentos no es un problema: la marca no caduca. */
    public function __construct(
        private readonly TimestampTransport $transport,
        private readonly ?string $policyOid = null,
        private readonly ?OpensslTimestamp $verifier = null,
        private readonly ?string $providerCode = null,
        private readonly ?string $providerCaChain = null,
        private readonly ?string $level = null,
    ) {
    }

    /**
     * El camino de la v1, que sigue valiendo para una instalación sin registro de
     * proveedores: todo sale del entorno. En cuanto hay un proveedor activo en la base, manda
     * la base (`ProviderRegistry::activeOrNull()`).
     */
    public static function fromEnvironment(): self
    {
        $config = PscConfig::fromEnvironment();
        $ca = getenv('OPENCLOCKIN_TSA_CAFILE');
        $caFile = $ca === false || trim($ca) === '' ? null : trim($ca);

        // La cadena con la que se verifica se guarda con cada sello: si mañana se contrata a
        // otro PSC, los sellos de hoy tienen que seguir verificándose con ésta.
        $chain = $caFile === null ? null : @file_get_contents($caFile);

        $transport = $config->transport();

        return new self(
            $transport,
            $config->policyOid,
            new OpensslTimestamp(caFile: $caFile),
            'environment',
            is_string($chain) && str_contains($chain, 'BEGIN CERTIFICATE') ? $chain : null,
            // El nivel lo decide el transporte, no quien llama: el de fixtures del demo es una
            // TSA de pruebas (`test`); la TSA propia de la instancia firma con nuestra clave y
            // se declara `self_signed` (acredita integridad, no tercero); sólo un endpoint que
            // no es ninguna de las dos cosas puede ser la constancia de un PSC acreditado.
            $transport->isTestDouble()
                ? SealLevel::TEST
                : ($config->isInstanceTsa() ? SealLevel::SELF_SIGNED : SealLevel::PSC_NOM151),
        );
    }

    public function transport(): TimestampTransport
    {
        return $this->transport;
    }

    public function code(): string
    {
        return $this->providerCode ?? 'environment';
    }

    public function kind(): string
    {
        return self::KIND_RFC3161;
    }

    /**
     * Un token RFC 3161 es una constancia de un tercero: `psc_nom151` si quien firma está
     * acreditado, `test` si es una TSA de pruebas. La diferencia la sabe quien construye el
     * cliente (el registro mira el entorno del proveedor); aquí sólo se guarda y se devuelve.
     */
    public function level(): string
    {
        return $this->level ?? SealLevel::PSC_NOM151;
    }

    public function policyOid(): ?string
    {
        return $this->policyOid;
    }

    public function caChainPem(): ?string
    {
        return $this->providerCaChain;
    }

    /**
     * @param string $recordHashHex SHA-256 de la marca, en hex minúsculas
     * @param string|null $nonce fijado sólo en pruebas; en producción es aleatorio
     */
    public function seal(string $punchUid, string $recordHashHex, ?string $nonce = null): SealOutcome
    {
        if (preg_match('/^[0-9a-f]{64}$/', $recordHashHex) !== 1) {
            return SealOutcome::review('el hash de la marca no es un SHA-256 en hex: "' . $recordHashHex . '"');
        }

        $nonce ??= self::newNonce();

        try {
            $request = new TimeStampRequest(
                (string) hex2bin($recordHashHex),
                $this->policyOid,
                DigestAlgorithm::Sha256,
                $nonce,
                true,
            );
        } catch (TimestampException $e) {
            // Configuración inválida (una política que no es un OID, por ejemplo): reintentar
            // la misma petición no la va a arreglar.
            return SealOutcome::review('no se pudo construir la petición de sello: ' . $e->getMessage());
        }

        try {
            $reply = $this->transport->query($request->toDer());
        } catch (TransportException $e) {
            return $e->permanent ? SealOutcome::review($e->getMessage()) : SealOutcome::retry($e->getMessage());
        }

        try {
            $response = TimeStampResponse::fromDer($reply);
        } catch (TimestampException $e) {
            return SealOutcome::retry('el PSC devolvió algo que no es un TimeStampResp: ' . $e->getMessage());
        }

        if ($response->isGranted()) {
            return $this->accept($response, $punchUid, $recordHashHex, $nonce);
        }

        if ($response->status() === PkiStatus::Waiting) {
            return SealOutcome::retry('el PSC dejó la petición en espera (waiting)');
        }

        if ($response->status() === PkiStatus::Rejection) {
            return $this->translateRejection($response);
        }

        return SealOutcome::review(sprintf(
            'el PSC contestó %s: hay que mirar el certificado antes de seguir sellando',
            $response->status()->label(),
        ));
    }

    private function accept(
        TimeStampResponse $response,
        string $punchUid,
        string $recordHashHex,
        string $nonce,
    ): SealOutcome {
        $token = $response->tokenDer();
        $tstInfo = $response->token();

        if ($token === null || $tstInfo === null) {
            return SealOutcome::retry('el PSC concedió el sello pero no mandó el token');
        }

        $imprint = $tstInfo->messageImprint();

        if ($imprint->algorithm() !== DigestAlgorithm::Sha256) {
            return SealOutcome::review(sprintf(
                'el token sella la huella con %s, y la marca es SHA-256: no compromete este documento',
                $imprint->algorithmOid(),
            ));
        }

        if ($imprint->hashedMessage() !== (string) hex2bin($recordHashHex)) {
            return SealOutcome::review(sprintf(
                'el token compromete otra huella (%s) y no el record_hash de la marca',
                $imprint->hashedMessageHex(),
            ));
        }

        if ($tstInfo->nonce() !== null && $tstInfo->nonce() !== $nonce) {
            return SealOutcome::review('el token contesta a otra petición: el nonce no es el que se mandó');
        }

        if ($this->policyOid !== null && $tstInfo->policy() !== $this->policyOid) {
            return SealOutcome::review(sprintf(
                'se pidió la política %s y el token viene con %s',
                $this->policyOid,
                $tstInfo->policy(),
            ));
        }

        if ($this->verifier !== null) {
            $verification = $this->verifier->verify($token, $recordHashHex);
            if ($verification['status'] === 'failed') {
                return SealOutcome::review('el token no supera la verificación de openssl: ' . $verification['detail']);
            }
        }

        $seal = new SealRecord(
            punchUid: $punchUid,
            tokenDer: $token,
            messageImprintHex: $recordHashHex,
            policyOid: $tstInfo->policy(),
            serialNumber: $tstInfo->serialNumber(),
            genTime: $tstInfo->genTime(),
            tsaSubject: $tstInfo->tsaSubject(),
            providerCode: $this->code(),
            caChainPem: $this->providerCaChain,
            level: $this->level(),
        );

        return SealOutcome::sealed($seal);
    }

    private function translateRejection(TimeStampResponse $response): SealOutcome
    {
        $labels = $response->failInfoLabels();
        $detail = $labels === [] ? 'sin failInfo' : implode(', ', $labels);
        $strings = $response->statusStrings();
        if ($strings !== []) {
            $detail .= ' — ' . implode(' / ', $strings);
        }

        $permanent = array_filter(
            $response->failInfo(),
            static fn (PkiFailureInfo $info): bool => in_array($info, self::permanentFailures(), true),
        );

        if ($permanent !== []) {
            return SealOutcome::review('el PSC rechazó la petición y no es reintentable: ' . $detail);
        }

        return SealOutcome::retry('el PSC rechazó la petición por ahora: ' . $detail);
    }

    /**
     * Los `failInfo` que no dependen del momento: reintentar con la misma configuración da
     * el mismo rechazo. `timeNotAvailable`, `systemFailure` y `addInfoNotAvailable` son del
     * PSC o del momento, y esos sí se reintentan.
     *
     * @return list<PkiFailureInfo>
     */
    private static function permanentFailures(): array
    {
        return [
            PkiFailureInfo::BadAlg,
            PkiFailureInfo::BadRequest,
            PkiFailureInfo::BadDataFormat,
            PkiFailureInfo::UnacceptedPolicy,
            PkiFailureInfo::UnacceptedExtension,
        ];
    }

    /**
     * Nonce aleatorio de 63 bits, en decimal: el PSC lo devuelve tal cual y así se sabe que
     * la respuesta es de esta petición y no de una repetida.
     */
    private static function newNonce(): string
    {
        return (string) random_int(1, PHP_INT_MAX);
    }
}
