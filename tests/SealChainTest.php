<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\Ledger;
use OpenClockIn\OpensslTimestamp;
use OpenClockIn\PunchRecord;
use OpenClockIn\SealRecord;
use OpenClockIn\Tests\Support\TimestampFixture;
use PDOException;

/**
 * La cadena marca → hash → sello, con tokens de fixture de una TSA local.
 *
 * Lo que demuestra: la huella que el sello compromete es el hash de la marca, el token
 * guardado es el que llegó (no se reescribe) y la verificación no se cree a sí misma:
 * la hace openssl sobre el DER.
 */
final class SealChainTest extends LedgerTestCase
{
    public function testTheSealChainVerifiesEndToEndWithAnExternalImplementation(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $expected = TimestampFixture::expected();

        $hash = $ledger->appendPunch($this->fixturePunch());
        self::assertSame(TimestampFixture::recordHashHex(), $hash, 'la marca de fixture debe hashear igual que el fixture');
        self::assertSame((string) $expected['punch']['kind'], 'in');

        $ledger->recordSeal(new SealRecord(
            punchUid: (string) $expected['punch']['uid'],
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: (string) $expected['seal']['message_imprint'],
            policyOid: (string) $expected['seal']['policy_oid'],
            serialNumber: (string) $expected['seal']['serial_number'],
            genTime: $this->instant((string) $expected['seal']['gen_time']),
            tsaSubject: 'CN=OpenClockIn Local Test TSA',
        ));

        $ledger->recordSealRefresh(
            $this->sealUidOf((string) $expected['punch']['uid']),
            TimestampFixture::refreshToken(),
            (string) $expected['refresh']['policy_oid'],
            (string) $expected['refresh']['serial_number'],
            $this->instant((string) $expected['refresh']['gen_time']),
        );

        $report = $this->verifier()->verifyAll();

        self::assertSame([], $report['failures'], 'la cadena completa debe verificar sin fallos');
        self::assertSame(1, $report['totals']['seals']);
        self::assertSame(1, $report['totals']['seal_refreshes']);

        $punch = $report['punches'][0];
        self::assertTrue($punch['ok']);
        self::assertSame('ok', $punch['seal']['openssl'], 'openssl debe validar el token y su huella');
        self::assertSame('ok', $punch['seal_refreshes'][0]['openssl']);
        self::assertSame($hash, $punch['seal']['message_imprint']);
        self::assertSame(hash('sha256', TimestampFixture::punchToken()), $punch['seal']['token_sha256']);
    }

    public function testASealWhoseImprintIsNotThePunchHashIsRejectedByTheDatabase(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $punch = $this->fixturePunch();
        $ledger->appendPunch($punch);

        $this->expectException(PDOException::class);
        $this->expectExceptionCode('23514');

        $ledger->recordSeal(new SealRecord(
            punchUid: $punch->uid,
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: str_repeat('ab', 32),
            policyOid: '1.2.3.4.1',
            serialNumber: '3',
            genTime: $this->instant('2026-12-13T08:00:00.000000Z'),
        ));
    }

    public function testATokenThatStampsAnotherDigestIsCaughtByTheVerifier(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $punch = $this->fixturePunch();
        $ledger->appendPunch($punch);

        // El token de refrendo sella otro digest; la base no puede saberlo (sólo ve
        // bytes), pero openssl sí, y por eso el verificador lo denuncia.
        $ledger->recordSeal(new SealRecord(
            punchUid: $punch->uid,
            tokenDer: TimestampFixture::refreshToken(),
            messageImprintHex: TimestampFixture::recordHashHex(),
            policyOid: '1.2.3.4.1',
            serialNumber: '4',
            genTime: $this->instant('2026-12-13T08:00:00.000000Z'),
        ));

        $report = $this->verifier()->verifyAll();

        self::assertNotSame([], $report['failures']);
        self::assertSame('failed', $report['punches'][0]['seal']['openssl']);
        self::assertStringContainsString('sello·enlace', implode("\n", $report['failures']));
    }

    public function testTheVerifierDetectsADocumentThatDoesNotMatchItsColumns(): void
    {
        $pdo = $this->database->pdo();
        $punch = $this->fixturePunch();

        // INSERT directo saltándose el registro: el hash cuadra con el documento, pero
        // el documento dice otra hora que la columna. La base no puede detectarlo
        // (no reimplementa la canonicalización); el verificador, sí.
        $canonical = str_replace(
            '2026-12-13T14:03:07.123456Z',
            '2026-12-13T14:03:07.000000Z',
            $this->canonicalOfFixture(),
        );
        $statement = $pdo->prepare(
            'INSERT INTO punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash)
             SELECT :uid, w.uid, s.uid, :shift_date, :kind, :occurred_at, :origin, :canonical, decode(:record_hash, \'hex\')
               FROM worker w, site s WHERE w.code = :worker_code AND s.code = :site_code'
        );
        $statement->execute([
            ':uid' => $punch->uid,
            ':shift_date' => '2026-12-13',
            ':kind' => 'in',
            ':occurred_at' => '2026-12-13 14:03:07.123456',
            ':origin' => 'web',
            ':canonical' => $canonical,
            ':record_hash' => hash('sha256', $canonical),
            ':worker_code' => 'EMP-001',
            ':site_code' => 'MTY-01',
        ]);

        $report = (new ChainVerifier($pdo))->verifyAll();

        self::assertNotSame([], $report['failures']);
        self::assertStringContainsString('documento', implode("\n", $report['failures']));
    }

    private function verifier(): ChainVerifier
    {
        return new ChainVerifier(
            $this->database->pdo(),
            new \OpenClockIn\PunchCanonicalizer(),
            new OpensslTimestamp(caFile: TimestampFixture::caFile()),
        );
    }

    private function fixturePunch(): PunchRecord
    {
        $expected = TimestampFixture::expected();
        /** @var array<string, string> $punch */
        $punch = $expected['punch'];

        return new PunchRecord(
            $punch['uid'],
            $punch['worker_code'],
            $punch['site_code'],
            $punch['shift_date'],
            $punch['kind'],
            $this->instant($punch['occurred_at']),
            $punch['origin'],
        );
    }

    private function canonicalOfFixture(): string
    {
        return (new \OpenClockIn\PunchCanonicalizer())->punch($this->fixturePunch());
    }

    private function sealUidOf(string $punchUid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT uid FROM seal WHERE punch_uid = :uid');
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }
}
