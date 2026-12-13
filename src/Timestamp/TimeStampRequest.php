<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Timestamp;

/**
 * TimeStampReq ::= SEQUENCE {
 *   version INTEGER { v1(1) },
 *   messageImprint MessageImprint,
 *   reqPolicy TSAPolicyId OPTIONAL,
 *   nonce INTEGER OPTIONAL,
 *   certReq BOOLEAN DEFAULT FALSE,
 *   extensions [0] IMPLICIT Extensions OPTIONAL }
 *
 * RFC 3161 §2.4.1, que NOM-151 A.2.1 exige respetar.
 */
final class TimeStampRequest
{
    public const VERSION = 1;

    /**
     * @param string $hashedMessage huella binaria (no hexadecimal)
     * @param string|null $policyOid OID de la política del PSC (A.2.2)
     * @param string|null $nonce entero decimal positivo para correlacionar la respuesta
     */
    public function __construct(
        private readonly string $hashedMessage,
        private readonly ?string $policyOid = null,
        private readonly DigestAlgorithm $digestAlgorithm = DigestAlgorithm::Sha256,
        private readonly ?string $nonce = null,
        private readonly bool $certReq = false,
    ) {
        if ($policyOid !== null) {
            Oid::encode($policyOid);
        }

        if ($nonce !== null && preg_match('/^(0|[1-9][0-9]*)$/', $nonce) !== 1) {
            throw new TimestampException(sprintf('Nonce no válido: "%s"', $nonce));
        }

        $this->messageImprint = MessageImprint::forDigest($digestAlgorithm, $hashedMessage);
    }

    private readonly MessageImprint $messageImprint;

    /**
     * Construye la huella a partir del contenido y devuelve la solicitud lista para enviar.
     */
    public static function forContent(
        string $content,
        ?string $policyOid = null,
        DigestAlgorithm $digestAlgorithm = DigestAlgorithm::Sha256,
        ?string $nonce = null,
        bool $certReq = false,
    ): self {
        return new self(
            $digestAlgorithm->hash($content),
            $policyOid,
            $digestAlgorithm,
            $nonce,
            $certReq,
        );
    }

    public function hashedMessage(): string
    {
        return $this->hashedMessage;
    }

    public function messageImprint(): MessageImprint
    {
        return $this->messageImprint;
    }

    public function policyOid(): ?string
    {
        return $this->policyOid;
    }

    public function digestAlgorithm(): DigestAlgorithm
    {
        return $this->digestAlgorithm;
    }

    public function nonce(): ?string
    {
        return $this->nonce;
    }

    public function isCertReq(): bool
    {
        return $this->certReq;
    }

    /**
     * DER del TimeStampReq, listo para POST con Content-Type application/timestamp-query.
     */
    public function toDer(): string
    {
        $body = DerWriter::integer(self::VERSION) . $this->messageImprint->toDer();

        if ($this->policyOid !== null) {
            $body .= DerWriter::oid($this->policyOid);
        }

        if ($this->nonce !== null) {
            $body .= DerWriter::integerFromDecimal($this->nonce);
        }

        if ($this->certReq) {
            $body .= DerWriter::boolean(true);
        }

        return DerWriter::sequence($body);
    }
}
