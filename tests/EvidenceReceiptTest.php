<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\EvidenceReceipt;
use OpenClockIn\OpensslTimestamp;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\PunchRecord;
use OpenClockIn\Tests\Support\TimestampFixture;
use PHPUnit\Framework\TestCase;

/**
 * El recibo, verificado **sin base de datos**: lo que hace `bin/verify-receipt` y lo que
 * permite que un tercero compruebe el papel en su máquina. Aquí se ejercitan las
 * comprobaciones y los cuatro veredictos sobre paquetes armados a mano, que es la única forma
 * de romperlos a propósito (un byte cambiado, un bloque que no cuadra, un refrendo que sella
 * otra cosa).
 *
 * Esta clase **no** hereda de `LedgerTestCase`: si tocara PostgreSQL no probaría nada de esto.
 */
final class EvidenceReceiptTest extends TestCase
{
    private const REFRESH_TOKEN_SHA = '62e59a627c41ce0d12d0c8e269c620a31697d24ed2d75aaf3234a0ec876b268d';

    public function testTheReceiptOfTheLocalTsaVerifiesWithoutADatabase(): void
    {
        $report = $this->verify($this->package());

        self::assertSame([], $report['failures'], 'el recibo válido no deja fallos');
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report));
        self::assertSame(0, EvidenceReceipt::exitCodeOf(EvidenceReceipt::verdictOf($report)));
        self::assertSame('ok', $report['seal']['openssl'], 'el token lo acepta openssl con la CA del PSC');
    }

    public function testOneChangedByteInTheDocumentIsRejected(): void
    {
        $package = $this->package();
        // Un solo carácter del documento canónico: el hash deja de salir y lo que el recibo
        // enseña deja de ser lo que dice el documento.
        $package['record']['canonical'] = str_replace('"origin":"web"', '"origin":"wev"', $package['record']['canonical']);

        $report = $this->verify($package);
        $verdict = EvidenceReceipt::verdictOf($report);

        self::assertSame(EvidenceReceipt::FAILED, $verdict);
        self::assertSame(1, EvidenceReceipt::exitCodeOf($verdict));
        self::assertNotEmpty($report['failures']);
        self::assertStringContainsString('documento·hash', implode("\n", $report['failures']));
        self::assertStringContainsString('documento·bloque', implode("\n", $report['failures']));
    }

    public function testAReceiptWithoutSealIsAMarkWithoutWitnessAndNotAGenericError(): void
    {
        $report = $this->verify($this->package(['seal' => null]));

        self::assertSame([], $report['failures'], 'la marca sin sello no es un fallo: es una marca sin constancia');
        self::assertSame(EvidenceReceipt::WITHOUT_WITNESS, EvidenceReceipt::verdictOf($report));
        self::assertSame(0, EvidenceReceipt::exitCodeOf(EvidenceReceipt::WITHOUT_WITNESS));
    }

    public function testWithoutTheCaOfThePscTheTokenIsNeverSaidOk(): void
    {
        $report = $this->verify($this->package(), withCa: false);

        self::assertSame([], $report['failures'], 'no poder verificar no es un fallo del recibo');
        self::assertSame('skipped', $report['seal']['openssl']);
        self::assertSame(EvidenceReceipt::UNVERIFIED, EvidenceReceipt::verdictOf($report), 'sin CA no se dice «verificado»');
        self::assertSame(2, EvidenceReceipt::exitCodeOf(EvidenceReceipt::verdictOf($report)));
    }

    public function testWithoutOpensslTheTokenIsAlsoUnverified(): void
    {
        $report = $this->verify($this->package(), binary: '/no/existe/openssl');

        self::assertSame('skipped', $report['seal']['openssl']);
        self::assertSame(EvidenceReceipt::UNVERIFIED, EvidenceReceipt::verdictOf($report));
    }

    public function testTheReceiptCarriesBothInstantsAndWhatEachOneAttests(): void
    {
        $receipt = EvidenceReceipt::fromJson($this->json($this->package()));
        $document = $receipt->document();

        self::assertSame('openclockin/evidence/v1', $receipt->format());
        self::assertSame('2026-12-13T14:03:07.123456Z', $document['record']['occurred_at']);
        self::assertSame('2026-12-13T07:47:09.000000Z', $document['seal']['gen_time']);
        self::assertArrayHasKey('attests', $document);
        self::assertStringContainsString('no que la persona estuviera ahí', $document['attests']['gen_time']);
        self::assertStringContainsString('libro append-only', $document['attests']['occurred_at']);
    }

    public function testARecordBlockThatDoesNotMatchTheHashedDocumentIsDetected(): void
    {
        // El ataque que el recibo tiene que deshacer: enseñar las 09:00 y comprometer un
        // documento de las 12:00. El hash sigue siendo el correcto de su documento.
        $package = $this->package();
        $package['record']['occurred_at'] = '2026-12-13T09:00:00.000000Z';

        $report = $this->verify($package);

        self::assertSame(EvidenceReceipt::FAILED, EvidenceReceipt::verdictOf($report));
        self::assertStringContainsString('documento·bloque', implode("\n", $report['failures']));
        self::assertStringContainsString('2026-12-13T09:00:00.000000Z', implode("\n", $report['failures']));
    }

    public function testARefreshMustSealThePreviousToken(): void
    {
        $good = $this->refreshEntry();
        $report = $this->verify($this->package(['seal_refreshes' => [$good]]));
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report), implode("\n", $report['failures']));
        self::assertSame(hash('sha256', TimestampFixture::punchToken()), $report['seal_refreshes'][0]['message_imprint']);
        self::assertSame(self::REFRESH_TOKEN_SHA, $good['token_sha256']);

        // Un refrendo que sella otra cosa: la huella no es la del token anterior.
        $bad = $good;
        $bad['message_imprint'] = str_repeat('ab', 32);
        $report = $this->verify($this->package(['seal_refreshes' => [$bad]]));

        self::assertSame(EvidenceReceipt::FAILED, EvidenceReceipt::verdictOf($report));
        self::assertStringContainsString('refrendo·huella', implode("\n", $report['failures']));
    }

    public function testACorrectionMustPointToTheHashInForce(): void
    {
        $package = $this->package(['corrections' => [$this->correctionEntry()]]);
        $report = $this->verify($package);
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report), implode("\n", $report['failures']));

        $bad = $this->correctionEntry();
        $bad['supersedes_hash'] = str_repeat('cd', 32);
        $report = $this->verify($this->package(['corrections' => [$bad]]));

        self::assertSame(EvidenceReceipt::FAILED, EvidenceReceipt::verdictOf($report));
        self::assertStringContainsString('corrección·enlace', implode("\n", $report['failures']));
    }

    public function testAnotherFormatVersionIsNotAccepted(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('formato no soportado');

        EvidenceReceipt::fromJson($this->json($this->package(['canon' => 'openclockin/evidence/v2'])));
    }

    public function testAPackageThatIsNotJsonIsRejectedWithItsReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('no es JSON');

        EvidenceReceipt::fromJson('{"canon": ');
    }

    /**
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    private function verify(array $document, bool $withCa = true, string $binary = 'openssl'): array
    {
        $verifier = new ChainVerifier(
            null,
            new PunchCanonicalizer(),
            new OpensslTimestamp($binary, $withCa ? TimestampFixture::caFile() : null),
        );

        return $verifier->verifyDocument($document);
    }

    /**
     * El paquete como lo emite `Ledger::issueEvidenceBundle()`, armado aquí para poder romperlo.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function package(array $overrides = []): array
    {
        /** @var array<string, string> $punch */
        $punch = TimestampFixture::expected()['punch'];
        /** @var array<string, string> $seal */
        $seal = TimestampFixture::expected()['seal'];

        $record = new PunchRecord(
            $punch['uid'],
            $punch['worker_code'],
            $punch['site_code'],
            $punch['shift_date'],
            $punch['kind'],
            new \DateTimeImmutable($punch['occurred_at'], new \DateTimeZone('UTC')),
            $punch['origin'],
        );
        $canonicalizer = new PunchCanonicalizer();
        $canonical = $canonicalizer->punch($record);
        $token = TimestampFixture::punchToken();

        $document = [
            'attests' => EvidenceReceipt::ATTESTED,
            'canon' => 'openclockin/evidence/v1',
            'record' => [
                'canonical' => $canonical,
                'kind' => $punch['kind'],
                'occurred_at' => $punch['occurred_at'],
                'origin' => $punch['origin'],
                'punch_uid' => $punch['uid'],
                'sha256' => hash('sha256', $canonical),
                'shift_date' => $punch['shift_date'],
                'site_code' => $punch['site_code'],
                'worker_code' => $punch['worker_code'],
            ],
            'seal' => [
                'gen_time' => $seal['gen_time'],
                'message_imprint' => hash('sha256', $canonical),
                'policy_oid' => $seal['policy_oid'],
                'serial_number' => $seal['serial_number'],
                'token' => base64_encode($token),
                'token_sha256' => hash('sha256', $token),
                'tsa_subject' => 'CN=TSA local de pruebas',
            ],
            'seal_refreshes' => [],
            'corrections' => [],
        ];

        foreach ($overrides as $key => $value) {
            $document[$key] = $value;
        }

        return $document;
    }

    /** @return array<string, string> */
    private function refreshEntry(): array
    {
        $token = TimestampFixture::refreshToken();
        /** @var array<string, string> $refresh */
        $refresh = TimestampFixture::expected()['refresh'];

        return [
            'gen_time' => $refresh['gen_time'],
            // Sella el token del sello, no la marca: eso es el refrendo de A.4.2.f.
            'message_imprint' => $refresh['message_imprint'],
            'policy_oid' => $refresh['policy_oid'],
            'serial_number' => $refresh['serial_number'],
            'token' => base64_encode($token),
            'token_sha256' => hash('sha256', $token),
            'uid' => '9d0f0d0e-0000-4000-8000-000000000001',
        ];
    }

    /** @return array<string, string> */
    private function correctionEntry(): array
    {
        /** @var array<string, string> $punch */
        $punch = TimestampFixture::expected()['punch'];
        $originalHash = TimestampFixture::recordHashHex();
        $correction = new \OpenClockIn\CorrectionRecord(
            '2b3c4d5e-0000-4000-8000-000000000002',
            $punch['uid'],
            '3c4d5e6f-0000-4000-8000-000000000003',
            $originalHash,
            'supervisor@ixaya.test',
            'Llegó 14:03 y marcó hasta 14:05',
            new \DateTimeImmutable('2026-12-13T15:00:00.000000Z', new \DateTimeZone('UTC')),
        );
        $canonical = (new PunchCanonicalizer())->correction($correction);

        return [
            'author' => $correction->author,
            'canonical' => $canonical,
            'corrects_uid' => $punch['uid'],
            'reason' => $correction->reason,
            'record_sha256' => hash('sha256', $canonical),
            'replaces_uid' => $correction->replacesPunchUid,
            'supersedes_hash' => $originalHash,
            'uid' => $correction->uid,
        ];
    }

    /** @param array<string, mixed> $document */
    private function json(array $document): string
    {
        return json_encode($document, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
