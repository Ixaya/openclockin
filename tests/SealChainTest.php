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
use PHPUnit\Framework\Attributes\DataProvider;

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

        // INSERT directo saltándose el registro, con los triggers apagados: el hash cuadra con
        // el documento, pero el documento dice otra hora que la columna. Con los triggers en
        // pie la base ya lo rechaza (migración 0003); apagados, el verificador es la red.
        $canonical = str_replace(
            '2026-12-13T14:03:07.123456Z',
            '2026-12-13T14:03:07.000000Z',
            $this->canonicalOfFixture(),
        );

        $this->withTriggersDisabled('punch', ['punch_verify_canonical'], function () use ($pdo, $punch, $canonical): void {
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
        });

        $report = (new ChainVerifier($pdo))->verifyAll();

        self::assertNotSame([], $report['failures']);
        self::assertStringContainsString('documento', implode("\n", $report['failures']));
    }

    /**
     * La misma fila que antes entraba por INSERT directo, ahora la para la base: el trigger
     * compara también el instante (migración 0003).
     */
    public function testTheDatabaseItselfRejectsThatDocumentWhileTheTriggersAreOn(): void
    {
        $pdo = $this->database->pdo();
        $punch = $this->fixturePunch();
        $canonical = str_replace(
            '2026-12-13T14:03:07.123456Z',
            '2026-12-13T14:03:07.000000Z',
            $this->canonicalOfFixture(),
        );

        try {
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
            self::fail('La base aceptó un documento con otro instante que la columna');
        } catch (PDOException $e) {
            self::assertSame('23514', $e->getCode());
            self::assertStringContainsString('occurred_at', $e->getMessage());
        }
    }

    /**
     * Los metadatos que el documento muestra (A.4.2) se re-derivan del token y cuadran.
     */
    public function testTheSealMetadataIsRederivedFromTheTokenAndMatches(): void
    {
        $this->appendSealedFixture($this->database->pdo());

        $report = $this->verifier()->verifyAll();

        self::assertSame([], $report['failures']);

        $expected = TimestampFixture::expected();
        $punch = $report['punches'][0];

        foreach (['sello·política', 'sello·serial', 'sello·genTime', 'refrendo·política', 'refrendo·serial', 'refrendo·genTime'] as $name) {
            self::assertTrue($this->checkNamed($punch, $name)['ok'], $name . ' debe verificar');
        }

        self::assertStringContainsString(
            (string) $expected['seal']['policy_oid'],
            (string) $this->checkNamed($punch, 'sello·política')['detail'],
        );
    }

    /**
     * Columnas retocadas con la firma intacta: la del sello y las del refrendo. Cada caso
     * apaga el trigger de inmutabilidad (dueño de la tabla puede), cambia una columna y
     * comprueba que el verificador falla **nombrando el campo**.
     *
     * @return array<string, array{string, string, string, string, string}>
     */
    public static function tamperedStampMetadata(): array
    {
        return [
            'política del sello' => ['seal', 'seal_append_only', 'policy_oid', '1.2.3.4.99', 'sello·política'],
            'serial del sello' => ['seal', 'seal_append_only', 'serial_number', '98765432109876543210', 'sello·serial'],
            'genTime del sello' => ['seal', 'seal_append_only', 'gen_time', '2026-12-13 07:47:11+00', 'sello·genTime'],
            'política del refrendo' => ['seal_refresh', 'seal_refresh_append_only', 'policy_oid', '1.2.3.4.99', 'refrendo·política'],
            'serial del refrendo' => ['seal_refresh', 'seal_refresh_append_only', 'serial_number', '98765432109876543210', 'refrendo·serial'],
            'genTime del refrendo' => ['seal_refresh', 'seal_refresh_append_only', 'gen_time', '2026-12-13 07:47:11+00', 'refrendo·genTime'],
        ];
    }

    #[DataProvider('tamperedStampMetadata')]
    public function testStampMetadataChangedInTheColumnIsCaughtNamingTheField(
        string $table,
        string $trigger,
        string $column,
        string $forged,
        string $checkName,
    ): void {
        $pdo = $this->database->pdo();
        $this->appendSealedFixture($pdo);
        $uid = $this->uidIn($table);

        $this->withTriggersDisabled($table, [$trigger], function () use ($pdo, $table, $column, $forged, $uid): void {
            $pdo->exec(sprintf("UPDATE %s SET %s = '%s' WHERE uid = '%s'", $table, $column, $forged, $uid));
        });

        $report = $this->verifier()->verifyAll();
        $failures = implode("\n", $report['failures']);

        self::assertNotSame([], $report['failures']);
        self::assertStringContainsString($checkName, $failures);
        self::assertStringContainsString($column, $failures, 'el fallo nombra la columna');
        self::assertSame(
            'ok',
            $report['punches'][0]['seal']['openssl'],
            'la firma del token sigue siendo válida: lo que miente es la fila',
        );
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

    /** Marca de fixture sellada y refrendada, lista para verificar. */
    private function appendSealedFixture(\PDO $pdo): void
    {
        $expected = TimestampFixture::expected();
        $ledger = new Ledger($pdo);
        $ledger->appendPunch($this->fixturePunch());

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
    }

    /** uid de la única fila de la tabla indicada (nombre controlado por el test). */
    private function uidIn(string $table): string
    {
        $uid = $this->database->pdo()->query('SELECT uid FROM ' . $table . ' LIMIT 1')->fetchColumn();
        self::assertIsString($uid, 'no hay fila en ' . $table);

        return $uid;
    }

    /**
     * @param array<string, mixed> $punch
     * @return array<string, mixed>
     */
    private function checkNamed(array $punch, string $name): array
    {
        foreach ($punch['checks'] as $check) {
            if ($check['name'] === $name) {
                return $check;
            }
        }

        self::fail('No se ejecutó la comprobación ' . $name);
    }
}
