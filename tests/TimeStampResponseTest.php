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
use OpenClockIn\Timestamp\PkiFailureInfo;
use OpenClockIn\Timestamp\PkiStatus;
use OpenClockIn\Timestamp\TimeStampResponse;
use OpenClockIn\Timestamp\TimestampException;
use PHPUnit\Framework\TestCase;

/**
 * TimeStampResp (RFC 3161 §2.4.2) sobre respuestas reales de `openssl ts -reply`.
 */
final class TimeStampResponseTest extends TestCase
{
    public function testUnaRespuestaConcedidaExponeLosCincoCamposExactos(): void
    {
        $response = TimeStampResponse::fromDer(Fixture::contents('response-granted.der'));

        self::assertTrue($response->isGranted());
        self::assertSame(PkiStatus::Granted, $response->status());
        self::assertSame('granted', $response->status()->label());
        self::assertSame([], $response->failInfo());

        $tstInfo = $response->token();
        self::assertNotNull($tstInfo, 'Una respuesta concedida siempre trae token');

        self::assertSame(1, $tstInfo->version());
        self::assertSame('1.2.3.4.1', $tstInfo->policy());
        self::assertSame('2.16.840.1.101.3.4.2.1', $tstInfo->messageImprint()->algorithmOid());
        self::assertSame(
            '4973796036D164204D871C6219AE60790F923FB2739AB4CC859A36D7D604B697',
            $tstInfo->messageImprint()->hashedMessageHex(),
        );
        self::assertSame('429', $tstInfo->serialNumber());
        self::assertSame('2026-12-13T07:48:01Z', $tstInfo->genTime()->format('Y-m-d\TH:i:s\Z'));
    }

    public function testElTokenSeEntregaByteAByteComoLoEmitioElPsc(): void
    {
        $response = TimeStampResponse::fromDer(Fixture::contents('response-granted.der'));

        self::assertSame(
            bin2hex(Fixture::contents('token-granted.der')),
            bin2hex((string) $response->tokenDer()),
            'NOM-151 A.4.1: el TimeStampToken se conserva sin reescribirlo',
        );
    }

    public function testUnaRespuestaDeRechazoExponeElFailInfoSinLanzarExcepcion(): void
    {
        $response = TimeStampResponse::fromDer(Fixture::contents('response-rejection-policy.der'));

        self::assertSame(PkiStatus::Rejection, $response->status());
        self::assertSame('rejection', $response->status()->label());
        self::assertFalse($response->isGranted());
        self::assertSame([PkiFailureInfo::UnacceptedPolicy], $response->failInfo());
        self::assertSame(['unacceptedPolicy'], $response->failInfoLabels());
        self::assertSame(['Requested policy is not supported.'], $response->statusStrings());
        self::assertNull($response->tokenDer());
        self::assertNull($response->token());
    }

    public function testUnAlgoritmoNoSoportadoSeReportaComoBadAlg(): void
    {
        $response = TimeStampResponse::fromDer(Fixture::contents('response-rejection-badalg.der'));

        self::assertSame(PkiStatus::Rejection, $response->status());
        self::assertSame([PkiFailureInfo::BadAlg], $response->failInfo());
        self::assertSame(['badAlg'], $response->failInfoLabels());
        self::assertSame(['Message digest algorithm is not supported.'], $response->statusStrings());
    }

    public function testUnaExtensionDesconocidaNoRompeElParserYSeConservaComoBytes(): void
    {
        $response = TimeStampResponse::fromDer(Fixture::contents('response-unknown-extension.der'));

        self::assertTrue($response->isGranted());

        $tstInfo = $response->token();
        self::assertNotNull($tstInfo);

        // Los cinco campos siguen intactos pese a la extensión que no conocemos.
        self::assertSame(1, $tstInfo->version());
        self::assertSame('1.2.3.4.1', $tstInfo->policy());
        self::assertSame('429', $tstInfo->serialNumber());
        self::assertSame('2026-12-13T07:48:01Z', $tstInfo->genTime()->format('Y-m-d\TH:i:s\Z'));

        self::assertCount(1, $tstInfo->extensions());
        $extension = $tstInfo->extension('1.2.3.4.99');

        self::assertNotNull($extension);
        self::assertFalse($extension->isCritical(), 'NOM-151 A.7: las extensiones son no críticas');
        self::assertSame('DEADBEEF00', $extension->valueHex(), 'El valor se conserva tal cual, sin interpretar');
        self::assertSame("\xDE\xAD\xBE\xEF\x00", $extension->value());
    }

    public function testGrantedWithModsCuentaComoConcedida(): void
    {
        $response = TimeStampResponse::fromDer(
            DerWriter::sequence(DerWriter::sequence(DerWriter::integer(1))),
        );

        self::assertSame(PkiStatus::GrantedWithMods, $response->status());
        self::assertSame('grantedWithMods', $response->status()->label());
        self::assertTrue($response->isGranted());
        self::assertNull($response->tokenDer());
    }

    public function testLosEstadosDeEsperaYAvisoSeDistinguen(): void
    {
        self::assertSame(PkiStatus::Waiting, $this->statusOf(3));
        self::assertSame(PkiStatus::RevocationWarning, $this->statusOf(4));
        self::assertSame(PkiStatus::RevocationNotification, $this->statusOf(5));
    }

    public function testUnEstadoDesconocidoSeRechaza(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('PKIStatus desconocido');

        TimeStampResponse::fromDer(DerWriter::sequence(DerWriter::sequence(DerWriter::integer(9))));
    }

    public function testUnTokenQueNoEsCmsSignedDataSeRechaza(): void
    {
        $notCms = DerWriter::sequence(
            DerWriter::oid('1.2.840.113549.1.7.1') . DerWriter::explicitContext(0, DerWriter::octetString('x')),
        );

        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('no es un CMS SignedData');

        TimeStampResponse::fromDer(
            DerWriter::sequence(DerWriter::sequence(DerWriter::integer(0)) . $notCms),
        );
    }

    public function testLosBytesSobrantesFueraDeLaRespuestaSeRechazan(): void
    {
        $this->expectException(TimestampException::class);
        $this->expectExceptionMessage('Bytes sobrantes');

        TimeStampResponse::fromDer(Fixture::contents('response-granted.der') . "\x00");
    }

    public function testUnaRespuestaTruncadaSeRechaza(): void
    {
        $this->expectException(TimestampException::class);

        TimeStampResponse::fromDer(substr(Fixture::contents('response-granted.der'), 0, -5));
    }

    public function testUnFailInfoConVariosBitsSeExponeCompleto(): void
    {
        $statusInfo = DerWriter::sequence(
            DerWriter::integer(2) . DerWriter::bitStringFromBitPositions([0, 15]),
        );

        $response = TimeStampResponse::fromDer(DerWriter::sequence($statusInfo));

        self::assertSame([PkiFailureInfo::BadAlg, PkiFailureInfo::UnacceptedPolicy], $response->failInfo());
        self::assertSame(['badAlg', 'unacceptedPolicy'], $response->failInfoLabels());
        self::assertSame('008001', strtoupper(bin2hex((string) $response->failInfoBitString())));
    }

    private function statusOf(int $status): PkiStatus
    {
        return TimeStampResponse::fromDer(
            DerWriter::sequence(DerWriter::sequence(DerWriter::integer($status))),
        )->status();
    }
}
