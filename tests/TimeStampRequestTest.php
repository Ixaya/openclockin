<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tests;

use OpenClockIn\Timestamp\DerElement;
use OpenClockIn\Timestamp\DerReader;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimeStampRequest;
use OpenClockIn\Timestamp\TimestampException;
use PHPUnit\Framework\TestCase;

/**
 * TimeStampReq (RFC 3161 §2.4.1). El vector de fixtures/request-sha256.der lo emitió
 * `openssl ts -query`, no este código: la comparación es contra otra implementación.
 */
final class TimeStampRequestTest extends TestCase
{
    private const HUELLA_SHA256 = '4973796036d164204d871c6219ae60790f923fb2739ab4cc859a36d7d604b697';
    private const POLITICA = '1.2.3.4.1';

    public function testElDerEsIdenticoOctetoAOctetoAlVectorDeOpenSsl(): void
    {
        $request = new TimeStampRequest(
            hex2bin(self::HUELLA_SHA256),
            self::POLITICA,
            DigestAlgorithm::Sha256,
            null,
            true,
        );

        self::assertSame(
            Fixture::hex('request-sha256.der'),
            strtoupper(bin2hex($request->toDer())),
            'El DER difiere del que produce openssl ts -query para la misma huella y política',
        );
    }

    public function testLaSolicitudDesdeElContenidoReproduceElMismoVector(): void
    {
        $request = TimeStampRequest::forContent(
            Fixture::contents('payload.bin'),
            self::POLITICA,
            DigestAlgorithm::Sha256,
            null,
            true,
        );

        self::assertSame(Fixture::hex('request-sha256.der'), strtoupper(bin2hex($request->toDer())));
        self::assertSame(self::HUELLA_SHA256, bin2hex($request->hashedMessage()));
    }

    public function testLaEstructuraTieneLosCamposEnElOrdenDeLaNorma(): void
    {
        $fields = $this->fields(new TimeStampRequest(
            hex2bin(self::HUELLA_SHA256),
            self::POLITICA,
            DigestAlgorithm::Sha256,
            null,
            true,
        ));

        self::assertCount(4, $fields);
        self::assertSame(DerElement::TAG_INTEGER, $fields[0]->tag());
        self::assertSame(1, $fields[0]->unsignedInteger());
        self::assertSame(DerElement::TAG_SEQUENCE, $fields[1]->tag(), 'messageImprint');
        self::assertSame(self::POLITICA, $fields[2]->asOid(), 'reqPolicy');
        self::assertSame(DerElement::TAG_BOOLEAN, $fields[3]->tag(), 'certReq');
        self::assertSame("\xFF", $fields[3]->value());
    }

    public function testLosCamposOpcionalesSeOmitenCuandoNoSePiden(): void
    {
        $request = new TimeStampRequest(hex2bin(self::HUELLA_SHA256));
        $fields = $this->fields($request);

        self::assertCount(2, $fields, 'Sin política, nonce ni certReq sólo quedan versión y huella');
        self::assertNull($request->policyOid());
        self::assertNull($request->nonce());
        self::assertFalse($request->isCertReq());
        self::assertSame(DigestAlgorithm::Sha256, $request->digestAlgorithm());
    }

    public function testElNonceSeCodificaComoEntero(): void
    {
        $fields = $this->fields(new TimeStampRequest(
            hex2bin(self::HUELLA_SHA256),
            self::POLITICA,
            DigestAlgorithm::Sha256,
            '12648430',
            true,
        ));

        self::assertCount(5, $fields);
        self::assertSame(DerElement::TAG_INTEGER, $fields[3]->tag());
        self::assertSame(12648430, $fields[3]->unsignedInteger());
        self::assertSame('C0FFEE', strtoupper(bin2hex(DerElement::magnitude($fields[3]->value()))));
    }

    public function testElNonceGrandeNoPierdePrecision(): void
    {
        // 2^128: el entero no cabe en un int ni en un float de PHP.
        $nonce = '340282366920938463463374607431768211456';
        $fields = $this->fields(new TimeStampRequest(
            hex2bin(self::HUELLA_SHA256),
            null,
            DigestAlgorithm::Sha256,
            $nonce,
        ));

        self::assertSame(DerElement::TAG_INTEGER, $fields[2]->tag());
        self::assertSame(
            '02' . '11' . '01' . str_repeat('00', 16),
            strtoupper(bin2hex($fields[2]->raw())),
            '2^128 en DER: 0x01 seguido de 16 ceros, sin pasar por coma flotante',
        );
    }

    public function testElAlgoritmoDeDigestionEsConfigurable(): void
    {
        $huella384 = DigestAlgorithm::Sha384->hash('contenido de prueba');

        $fields = $this->fields(new TimeStampRequest($huella384, self::POLITICA, DigestAlgorithm::Sha384));
        $imprint = $fields[1]->children();

        self::assertSame('2.16.840.1.101.3.4.2.2', $imprint[0]->children()[0]->asOid());
        self::assertSame(48, strlen($imprint[1]->value()));
    }

    public function testUnaHuellaDeLongitudIncorrectaNoSeAcepta(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('debe medir 32 bytes');

        new TimeStampRequest(random_bytes(20), self::POLITICA, DigestAlgorithm::Sha256);
    }

    public function testUnOidDePoliticaNoCanonicoNoSeAcepta(): void
    {
        $this->expectException(TimestampException::class);

        new TimeStampRequest(hex2bin(self::HUELLA_SHA256), '1.2.03.4');
    }

    public function testUnNonceInvalidoNoSeAcepta(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Nonce no válido');

        new TimeStampRequest(hex2bin(self::HUELLA_SHA256), self::POLITICA, DigestAlgorithm::Sha256, '-7');
    }

    /**
     * @return list<DerElement>
     */
    private function fields(TimeStampRequest $request): array
    {
        return (new DerReader($request->toDer()))->readExpected(DerElement::TAG_SEQUENCE)->children();
    }
}
