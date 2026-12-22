<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Anchor\OtsProof;
use OpenClockIn\Tests\Support\OtsFixture;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * El lector y escritor del formato `.ots`.
 *
 * La prueba que de verdad importa es la del vector real: un `.ots` que devolvió un calendario
 * público y que este código tiene que entender byte a byte. Si el formato se interpretara mal,
 * la verificación de una prueba de hace dos años fallaría sin que nada más se rompiera.
 */
final class OtsProofTest extends TestCase
{
    public function testARealProofFromAPublicCalendarIsReadAndWrittenBackByteForByte(): void
    {
        $bytes = (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true);
        $proof = OtsProof::parse($bytes);

        self::assertSame(OtsFixture::REAL_DIGEST, $proof->digestHex(), 'la huella que viaja en la prueba');
        self::assertSame($bytes, $proof->toBytes(), 'leer y volver a escribir tiene que dar los mismos bytes');
        self::assertTrue($proof->anchors((string) hex2bin(OtsFixture::REAL_DIGEST)));
    }

    public function testTheRealProofOnlyHasAPendingAttestationFromItsCalendar(): void
    {
        $attestations = OtsFixture::realProof()->attestations();

        self::assertCount(1, $attestations);
        self::assertSame('pending', $attestations[0]['type']);
        self::assertSame('https://alice.btc.calendar.opentimestamps.org', $attestations[0]['uri']);
        self::assertFalse(OtsFixture::realProof()->hasBitcoinAttestation());
        self::assertNotEmpty($attestations[0]['path'], 'el camino de operaciones desde la huella');
    }

    /**
     * Criterio de la tarjeta: en la prueba no viaja ningún dato de la persona. El formato no
     * tiene dónde llevarlos, y esto lo comprueba sobre los bytes: ni el código de trabajador, ni
     * el nombre, ni el documento canónico están dentro.
     */
    public function testTheProofCarriesTheDigestAndNothingButTheDigest(): void
    {
        $canonicalDocument = '{"kind":"in","occurred_at":"2026-12-22T13:00:00.000000Z","origin":"web","punch_uid":"c78abdab-e3fa-4a2d-ba63-83cf623b7c02","shift_date":"2026-12-22","site_code":"MTY-01","worker_code":"EMP-001"}';
        $digest = hash('sha256', $canonicalDocument, true);

        $fixture = OtsFixture::confirmed($digest);
        $bytes = $fixture['proof'];

        self::assertStringNotContainsString('EMP-001', $bytes);
        self::assertStringNotContainsString('2026-12-22', $bytes);
        self::assertStringNotContainsString('c78abdab', $bytes);
        self::assertStringNotContainsString('Trabajadora', $bytes);

        // La única cosa que identifica el documento es su huella.
        self::assertStringContainsString($digest, $bytes);
        self::assertSame(bin2hex($digest), OtsProof::parse($bytes)->digestHex());
    }

    public function testAProofForAnotherDigestIsNotAcceptedAsAnchoringOurs(): void
    {
        $proof = OtsFixture::realProof();

        self::assertFalse($proof->anchors(str_repeat("\x00", 32)));
    }

    public function testTheHeaderMagicIsCheckedBeforeAnythingElse(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no es una prueba de OpenTimestamps');

        OtsProof::parse(str_repeat('x', 100));
    }

    public function testATruncatedProofIsRejectedInsteadOfGuessed(): void
    {
        $bytes = (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true);

        $this->expectException(RuntimeException::class);
        OtsProof::parse(substr($bytes, 0, 120));
    }

    public function testExtraBytesAtTheEndAreRejected(): void
    {
        $bytes = (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('sobran');

        OtsProof::parse($bytes . 'basura');
    }

    public function testAnUnsupportedVersionIsSaidOutLoud(): void
    {
        $bytes = (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true);
        $bytes[31] = chr(9); // versión mayor

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('versión de prueba no soportada');

        OtsProof::parse($bytes);
    }

    public function testTwoProofsOfTheSameDigestCanBeMergedAndKeepBothAttestations(): void
    {
        $digest = hash('sha256', 'una marca', true);

        $first = OtsFixture::confirmed($digest, 870_000);
        $merged = OtsProof::forDigest($digest);
        self::assertTrue($merged->mergeResponse(bin2hex($digest), substr($first["proof"], 65)));

        $second = OtsFixture::confirmed($digest, 870_001);
        self::assertTrue($merged->mergeResponse(bin2hex($digest), substr($second["proof"], 65)));

        $heights = [];
        foreach ($merged->attestations() as $attestation) {
            $heights[] = $attestation['height'];
        }
        sort($heights);

        self::assertSame([870_000, 870_001], $heights);
    }

    public function testProofsOfDifferentDigestsRefuseToMerge(): void
    {
        $one = OtsProof::forDigest(hash('sha256', 'una', true));
        $other = OtsProof::forDigest(hash('sha256', 'otra', true));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('huellas distintas');

        $one->merge($other);
    }
}
