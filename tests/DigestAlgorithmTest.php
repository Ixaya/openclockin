<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tests;

use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimestampException;
use PHPUnit\Framework\TestCase;

/**
 * Huellas conocidas: los valores de SHA-1/256/384/512 de "abc" son los del FIPS 180-4 y los
 * confirma `sha256sum` de coreutils.
 */
final class DigestAlgorithmTest extends TestCase
{
    public function testSha256EsElValorPorOmisionYCoincideConCoreutils(): void
    {
        self::assertSame('2.16.840.1.101.3.4.2.1', DigestAlgorithm::Sha256->oid());
        self::assertSame(32, DigestAlgorithm::Sha256->digestLength());
        self::assertSame(
            'ba7816bf8f01cfea414140de5dae2223b00361a396177a9cb410ff61f20015ad',
            bin2hex(DigestAlgorithm::Sha256->hash('abc')),
        );
    }

    public function testLosDemasAlgoritmosTambienCoinciden(): void
    {
        self::assertSame(
            'a9993e364706816aba3e25717850c26c9cd0d89d',
            bin2hex(DigestAlgorithm::Sha1->hash('abc')),
        );
        self::assertSame('1.3.14.3.2.26', DigestAlgorithm::Sha1->oid());

        self::assertSame(
            'cb00753f45a35e8bb5a03d699ac65007272c32ab0eded1631a8b605a43ff5bed'
            . '8086072ba1e7cc2358baeca134c825a7',
            bin2hex(DigestAlgorithm::Sha384->hash('abc')),
        );
        self::assertSame('2.16.840.1.101.3.4.2.2', DigestAlgorithm::Sha384->oid());

        self::assertSame(
            'ddaf35a193617abacc417349ae20413112e6fa4e89a97ea20a9eeee64b55d39a'
            . '2192992a274fc1a836ba3c23a3feebbd454d4423643ce80e2a9ac94fa54ca49f',
            bin2hex(DigestAlgorithm::Sha512->hash('abc')),
        );
        self::assertSame('2.16.840.1.101.3.4.2.3', DigestAlgorithm::Sha512->oid());
    }

    public function testElAlgorithmIdentifierCoincideConElDelVectorDeOpenSsl(): void
    {
        self::assertSame(
            '300D06096086480165030402010500',
            strtoupper(bin2hex(DigestAlgorithm::Sha256->algorithmIdentifier())),
            'AlgorithmIdentifier ::= SEQUENCE { OID, NULL }, tal como lo emite openssl ts',
        );
    }

    public function testSePuedeRecuperarElAlgoritmoPorSuOid(): void
    {
        self::assertSame(DigestAlgorithm::Sha256, DigestAlgorithm::fromOid('2.16.840.1.101.3.4.2.1'));
        self::assertNull(DigestAlgorithm::fromOid('2.16.840.1.101.3.4.2.8'), 'Un SHA-3 no lo conocemos');
    }

    public function testElNombreNoDistingueMayusculas(): void
    {
        self::assertSame(DigestAlgorithm::Sha256, DigestAlgorithm::fromName('SHA256'));
        self::assertSame(DigestAlgorithm::Sha512, DigestAlgorithm::fromName('sha512'));
    }

    public function testUnAlgoritmoDesconocidoPorNombreSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('no soportado');

        DigestAlgorithm::fromName('md5');
    }
}
