<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Tests;

use OpenClockIn\Timestamp\DerElement;
use OpenClockIn\Timestamp\DerWriter;
use OpenClockIn\Timestamp\TstInfo;
use OpenClockIn\Timestamp\TimestampException;
use PHPUnit\Framework\TestCase;

/**
 * TSTInfo (RFC 3161 §2.4.2) con seriales que no caben en un int y extensiones que no conocemos.
 */
final class TstInfoTest extends TestCase
{
    private const HUELLA = '4973796036d164204d871c6219ae60790f923fb2739ab4cc859a36d7d604b697';

    public function testUnSerialGrandeSeExponeComoCadenaDecimalExacta(): void
    {
        // 0x0102...14 (20 octetos); el decimal se calculó fuera de PHP y no cabe en un int.
        $serial = "\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F\x10\x11\x12\x13\x14";

        $tstInfo = TstInfo::fromDer($this->buildTstInfo($serial));

        self::assertSame(
            '5753854965885600108575829560559299546819203860',
            $tstInfo->serialNumber(),
        );
    }

    public function testUnSerialCeroEsValido(): void
    {
        $tstInfo = TstInfo::fromDer($this->buildTstInfo("\x00"));

        self::assertSame('0', $tstInfo->serialNumber());
    }

    public function testVariasExtensionesSeConservanConSuCriticidad(): void
    {
        $extensions = DerWriter::tlv(
            0xA1,
            DerWriter::sequence(DerWriter::oid('1.2.3.4.99') . DerWriter::octetString("\xDE\xAD\xBE\xEF\x00"))
            . DerWriter::sequence(
                DerWriter::oid('1.2.3.4.100')
                . DerWriter::boolean(true)
                . DerWriter::octetString("\x01\x02"),
            ),
        );

        $tstInfo = TstInfo::fromDer($this->buildTstInfo("\x2A", $extensions));

        self::assertCount(2, $tstInfo->extensions());
        self::assertSame('1.2.3.4.99', $tstInfo->extensions()[0]->oid());
        self::assertFalse($tstInfo->extensions()[0]->isCritical());
        self::assertSame("\xDE\xAD\xBE\xEF\x00", $tstInfo->extensions()[0]->value());
        self::assertSame('1.2.3.4.100', $tstInfo->extensions()[1]->oid());
        self::assertTrue($tstInfo->extensions()[1]->isCritical());
        self::assertSame('0102', $tstInfo->extensions()[1]->valueHex());
        self::assertNull($tstInfo->extension('1.2.3.4.101'));
    }

    public function testUnCampoDesconocidoDespuesDeLosObligatoriosNoRompeLaLectura(): void
    {
        $tstInfo = TstInfo::fromDer(
            $this->buildTstInfo("\x2A", DerWriter::octetString('campo nuevo de una versión futura')),
        );

        self::assertSame('42', $tstInfo->serialNumber());
        self::assertSame([], $tstInfo->extensions());
    }

    public function testGenTimeConDesplazamientoSeNormalizaAUtc(): void
    {
        $tstInfo = TstInfo::fromDer($this->buildTstInfo("\x2A", '', '20261213074251+0200'));

        self::assertSame('2026-12-13T05:42:51Z', $tstInfo->genTime()->format('Y-m-d\TH:i:s\Z'));
    }

    public function testUnaVersionDistintaDeUnoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Versión de TSTInfo no soportada');

        TstInfo::fromDer(DerWriter::sequence(
            DerWriter::integer(2)
            . DerWriter::oid('1.2.3.4.1')
            . $this->imprint()
            . DerWriter::integer(1)
            . DerWriter::generalizedTimeUtc(new \DateTimeImmutable('2026-12-13T07:00:00Z')),
        ));
    }

    public function testUnTstInfoIncompletoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('cinco campos obligatorios');

        TstInfo::fromDer(DerWriter::sequence(
            DerWriter::integer(1)
            . DerWriter::oid('1.2.3.4.1')
            . $this->imprint()
            . DerWriter::integer(1),
        ));
    }

    public function testUnGenTimeNoInterpretableSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('genTime no interpretable');

        TstInfo::fromDer(DerWriter::sequence(
            DerWriter::integer(1)
            . DerWriter::oid('1.2.3.4.1')
            . $this->imprint()
            . DerWriter::integer(1)
            . DerWriter::tlv(DerElement::TAG_GENERALIZED_TIME, 'ayer por la tarde'),
        ));
    }

    private function buildTstInfo(string $serialBytes, string $trailing = '', string $genTime = '20261213074626Z'): string
    {
        return DerWriter::sequence(
            DerWriter::integer(1)
            . DerWriter::oid('1.2.3.4.1')
            . $this->imprint()
            . DerWriter::tlv(DerElement::TAG_INTEGER, $serialBytes)
            . DerWriter::tlv(DerElement::TAG_GENERALIZED_TIME, $genTime)
            . $trailing,
        );
    }

    private function imprint(): string
    {
        return DerWriter::sequence(
            DerWriter::sequence(
                DerWriter::oid('2.16.840.1.101.3.4.2.1') . DerWriter::null(),
            ) . DerWriter::octetString(hex2bin(self::HUELLA)),
        );
    }
}
