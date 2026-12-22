<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Anchor\MerkleProof;
use OpenClockIn\Anchor\OtsProof;
use OpenClockIn\Anchor\OtsVerifier;
use OpenClockIn\Tests\Support\OtsFixture;
use PHPUnit\Framework\TestCase;

/**
 * La verificación offline de una prueba de anclaje: qué afirma y qué no.
 *
 * Los tres estados que importan aquí son los que evitan mentir: `pending` (el calendario la
 * aceptó y no hay bloque), `confirmed` (hay bloque y la cabecera cuadra) y `unverified` (falta la
 * cabecera, así que no se afirma nada). Un cuarto, `failed`, es el que evita dar por bueno lo que
 * no se sostiene.
 */
final class OtsVerifierTest extends TestCase
{
    public function testARealPendingProofIsVerifiedAsPendingAndSaysItProvesNoInstant(): void
    {
        $proof = OtsFixture::realProof();
        $report = OtsVerifier::verify($proof, OtsFixture::REAL_DIGEST);

        self::assertSame(OtsVerifier::PENDING, $report['state']);
        self::assertNull($report['attested_at'], 'un pendiente no acredita ningún instante');
        self::assertSame('pending', $report['attestations'][0]['type']);

        foreach ($report['checks'] as $check) {
            self::assertTrue($check['ok'], 'comprobación ' . $check['id'] . ': ' . $check['detail']);
        }
    }

    public function testABitcoinAttestationWithItsHeaderVerifiesOfflineAndGivesTheBlockInstant(): void
    {
        $digest = hash('sha256', 'un documento canónico', true);
        $fixture = OtsFixture::confirmed($digest);
        $report = OtsVerifier::verify(OtsProof::parse($fixture['proof']), bin2hex($digest), [
            $fixture['height'] => $fixture['header'],
        ]);

        self::assertSame(OtsVerifier::CONFIRMED, $report['state']);
        self::assertSame('2025-12-17T19:33:20Z', $report['attested_at']);
        self::assertTrue($report['attestations'][0]['verified']);
        self::assertNotNull($report['attestations'][0]['block_hash'] ?? null);
    }

    public function testWithoutTheHeaderNothingIsClaimed(): void
    {
        $digest = hash('sha256', 'un documento canónico', true);
        $fixture = OtsFixture::confirmed($digest);
        $report = OtsVerifier::verify(OtsProof::parse($fixture['proof']), bin2hex($digest));

        self::assertSame(OtsVerifier::UNVERIFIED, $report['state'], 'sin cabecera no se afirma nada');
        self::assertArrayNotHasKey(0, array_filter($report['checks'], static fn (array $c): bool => $c['id'] === 'ancla·bloque' && $c['ok'] === true));
    }

    public function testAHeaderThatDoesNotCommitToTheProofFails(): void
    {
        $digest = hash('sha256', 'un documento canónico', true);
        $fixture = OtsFixture::confirmed($digest);
        $otherHeader = OtsFixture::headerFor(hash('sha256', 'otra cosa', true));

        $report = OtsVerifier::verify(OtsProof::parse($fixture['proof']), bin2hex($digest), [
            $fixture['height'] => bin2hex($otherHeader),
        ]);

        self::assertSame(OtsVerifier::FAILED, $report['state']);
        self::assertStringContainsString('no es la que compromete la prueba', $report['attestations'][0]['detail']);
    }

    public function testAProofThatAnchorsAnotherDigestFailsBeforeLookingAtAnyBlock(): void
    {
        $digest = hash('sha256', 'un documento canónico', true);
        $fixture = OtsFixture::confirmed($digest);

        $report = OtsVerifier::verify(OtsProof::parse($fixture['proof']), str_repeat('ab', 32), [
            $fixture['height'] => $fixture['header'],
        ]);

        self::assertSame(OtsVerifier::FAILED, $report['state']);
        self::assertStringContainsString('la prueba ancla', $report['checks'][0]['detail']);
    }

    public function testTheHeaderReaderAcceptsOnlyEightyBytes(): void
    {
        $this->expectException(\RuntimeException::class);
        OtsVerifier::header('00', 1);
    }

    /**
     * El árbol de merkle de un registro de transparencia, con las reglas de RFC 6962: la prueba
     * de inclusión se recalcula desde la hoja y tiene que dar la raíz publicada.
     */
    public function testAnInclusionProofRecalculatesTheRootForTreesOfAnySize(): void
    {
        for ($size = 1; $size <= 9; $size++) {
            $leaves = [];
            for ($i = 0; $i < $size; $i++) {
                $leaves[] = MerkleProof::leafHash('hoja ' . $i);
            }

            $root = bin2hex(MerkleProof::root($leaves));

            foreach ($leaves as $index => $leafHash) {
                $path = MerkleProof::pathFor($leaves, $index);
                self::assertTrue(
                    MerkleProof::verify('hoja ' . $index, $path, $root),
                    sprintf('árbol de %d hojas, hoja %d', $size, $index),
                );
            }
        }
    }

    public function testAnInclusionProofForAnotherLeafDoesNotVerify(): void
    {
        $leaves = array_map(static fn (int $i): string => MerkleProof::leafHash('hoja ' . $i), range(0, 5));
        $root = bin2hex(MerkleProof::root($leaves));
        $path = MerkleProof::pathFor($leaves, 2);

        self::assertFalse(MerkleProof::verify('otra hoja', $path, $root));
    }

    public function testATamperedPathDoesNotVerify(): void
    {
        $leaves = array_map(static fn (int $i): string => MerkleProof::leafHash('hoja ' . $i), range(0, 3));
        $root = bin2hex(MerkleProof::root($leaves));
        $path = MerkleProof::pathFor($leaves, 1);

        $path[0]['hash'] = str_repeat('00', 32);

        self::assertFalse(MerkleProof::verify('hoja 1', $path, $root));
    }
}
