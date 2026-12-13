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
use OpenClockIn\Timestamp\DerWriter;
use OpenClockIn\Timestamp\Oid;
use OpenClockIn\Timestamp\PkiFailureInfo;
use OpenClockIn\Timestamp\TimestampException;
use PHPUnit\Framework\TestCase;

/**
 * El codec DER tiene que ser estricto donde DER lo es: leer mal una longitud significa leer mal
 * una huella. Y tiene que codificar lo que OpenSSL acepta.
 */
final class DerReaderTest extends TestCase
{
    public function testLaLongitudIndefinidaDeBerSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Longitud indefinida');

        (new DerReader("\x30\x80\x00\x00"))->read();
    }

    public function testLaFormaLargaParaLongitudesCortasSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('no mínima');

        (new DerReader("\x04\x81\x05abcde"))->read();
    }

    public function testLaLongitudConCeroALaIzquierdaSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('octeto inicial cero');

        (new DerReader("\x04\x82\x00\x80" . str_repeat('a', 128)))->read();
    }

    public function testLaEtiquetaDeNumeroAltoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('número alto');

        (new DerReader("\x1F\x01\x00"))->read();
    }

    public function testUnElementoTruncadoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('truncado');

        (new DerReader("\x04\x05ab"))->read();
    }

    public function testSeDetectanLosBytesSobrantes(): void
    {
        $reader = new DerReader(DerWriter::integer(1) . "\xFF");

        self::assertSame(1, $reader->read()->unsignedInteger());
        self::assertTrue($reader->hasMore());
        self::assertSame(1, $reader->remaining());
    }

    public function testLasLongitudesSeCodificanEnFormaMinima(): void
    {
        self::assertSame('7F', strtoupper(bin2hex(DerWriter::length(127))));
        self::assertSame('8180', strtoupper(bin2hex(DerWriter::length(128))));
        self::assertSame('820100', strtoupper(bin2hex(DerWriter::length(256))));
        self::assertSame('83010000', strtoupper(bin2hex(DerWriter::length(65536))));
    }

    public function testLosEnterosPositivosLlevanCeroDeSignoCuandoHaceFalta(): void
    {
        self::assertSame('020100', strtoupper(bin2hex(DerWriter::integer(0))));
        self::assertSame('02017F', strtoupper(bin2hex(DerWriter::integer(127))));
        self::assertSame('02020080', strtoupper(bin2hex(DerWriter::integer(128))));
        // 0xFF00 tiene el bit alto puesto: DER exige el octeto 0x00 de signo.
        self::assertSame('020300FF00', strtoupper(bin2hex(DerWriter::integer(65280))));
    }

    public function testUnEnteroDecimalGrandeSeCodificaSinComaFlotante(): void
    {
        self::assertSame(
            '02050100000000',
            strtoupper(bin2hex(DerWriter::integerFromDecimal('4294967296'))),
        );
    }

    public function testLosOidSeCodificanComoDiceX690(): void
    {
        self::assertSame('2A030401', strtoupper(bin2hex(Oid::encode('1.2.3.4.1'))));
        self::assertSame('608648016503040201', strtoupper(bin2hex(Oid::encode('2.16.840.1.101.3.4.2.1'))));
        self::assertSame('2B0601040182370202', strtoupper(bin2hex(Oid::encode('1.3.6.1.4.1.311.2.2'))));
    }

    public function testLosOidSeDecodificanDeVuelta(): void
    {
        foreach (['1.2.3.4.1', '2.16.840.1.101.3.4.2.1', '1.3.6.1.4.1.311.2.2', '2.999.1'] as $oid) {
            self::assertSame($oid, Oid::decode(Oid::encode($oid)));
        }
    }

    public function testUnOidNoCanonicoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);

        Oid::encode('1.02.3');
    }

    public function testUnOidCodificadoConArcoNoMinimoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('no mínimo');

        Oid::decode("\x2A\x80\x03");
    }

    public function testLosBitsDeFailInfoSeCodificanYSeLeenIgual(): void
    {
        self::assertSame('0303000001', strtoupper(bin2hex(DerWriter::bitStringFromBitPositions([15]))));
        self::assertSame('03020780', strtoupper(bin2hex(DerWriter::bitStringFromBitPositions([0]))));
        self::assertSame('0303008001', strtoupper(bin2hex(DerWriter::bitStringFromBitPositions([0, 15]))));

        $element = (new DerReader(DerWriter::bitStringFromBitPositions([0, 15])))->read();

        self::assertSame([0, 15], PkiFailureInfo::bitPositions($element->value()));
    }

    public function testUnElementoPrimitivoNoTieneHijos(): void
    {
        $element = (new DerReader(DerWriter::octetString('x')))->read();

        self::assertSame(DerElement::TAG_OCTET_STRING, $element->tag());
        self::assertFalse($element->isConstructed());

        $this->expectException(TimestampException::class);

        $element->children();
    }
}
