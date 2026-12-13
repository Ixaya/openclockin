<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use InvalidArgumentException;
use OpenClockIn\CanonicalJson;
use OpenClockIn\CorrectionRecord;
use OpenClockIn\Instant;
use OpenClockIn\Ledger;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\PunchRecord;
use OpenClockIn\Tests\Support\TestDatabase;

/**
 * Criterio de aceptación: el mismo registro en dos bases distintas produce el mismo
 * hash. Es lo que permite recalcularlo años después, en otro servidor, sin la base
 * original.
 */
final class CanonicalizationTest extends LedgerTestCase
{
    public function testTheSameRecordInTwoDifferentDatabasesProducesTheSameHash(): void
    {
        $second = TestDatabase::create(dirname(__DIR__) . '/db/migrations');
        $second->migrate()->seed();

        try {
            $record = $this->punch('5b2f8f0e-9a0e-4f6a-8d0b-0c9f1b2a3d4e');

            $hashHere = (new Ledger($this->database->pdo()))->appendPunch($record);
            $hashThere = (new Ledger($second->pdo()))->appendPunch($record);

            self::assertSame($hashHere, $hashThere, 'el hash no puede depender de la base');

            $canonicalHere = $this->canonicalOf($this->database->pdo(), $record->uid);
            $canonicalThere = $this->canonicalOf($second->pdo(), $record->uid);
            self::assertSame($canonicalHere, $canonicalThere, 'el documento canónico es el mismo byte a byte');

            // Y los uuid internos de trabajador y centro sí son distintos: el hash no
            // los usa, justamente por eso los dos lados coinciden.
            self::assertNotSame(
                $this->workerIdOf($this->database->pdo()),
                $this->workerIdOf($second->pdo()),
            );
        } finally {
            $second->drop();
        }
    }

    public function testTheCanonicalFormIsPinnedByAHandWrittenVector(): void
    {
        $record = new PunchRecord(
            '0d9f3c1b-2a3e-4b5c-8d6e-7f8091a2b3c4',
            'EMP-777',
            'GDL-02',
            '2026-12-31',
            'out',
            Instant::fromCanonical('2026-12-31T23:59:59.000001Z'),
            'terminal',
        );

        $expected = '{"canon":"openclockin/punch/v1","kind":"out","occurred_at":"2026-12-31T23:59:59.000001Z",'
            . '"origin":"terminal","punch_uid":"0d9f3c1b-2a3e-4b5c-8d6e-7f8091a2b3c4","shift_date":"2026-12-31",'
            . '"site_code":"GDL-02","supersedes":null,"worker_code":"EMP-777"}';

        $canonical = (new PunchCanonicalizer())->punch($record);

        self::assertSame($expected, $canonical);
        self::assertSame(hash('sha256', $expected), hash('sha256', $canonical));
    }

    public function testKeyOrderInTheArrayDoesNotChangeTheBytes(): void
    {
        $document = ['worker_code' => 'EMP-001', 'kind' => 'in', 'canon' => 'x'];
        $shuffled = ['canon' => 'x', 'kind' => 'in', 'worker_code' => 'EMP-001'];

        self::assertSame(CanonicalJson::encode($document), CanonicalJson::encode($shuffled));
    }

    public function testTheDocumentCarriesNoDatabaseDependentField(): void
    {
        $document = (new PunchCanonicalizer())->punchDocument($this->punch('9a8b7c6d-5e4f-4a3b-9c2d-1e0f9a8b7c6d'));

        self::assertSame(
            ['canon', 'kind', 'occurred_at', 'origin', 'punch_uid', 'shift_date', 'site_code', 'supersedes', 'worker_code'],
            array_keys($document),
        );
        foreach (['id', 'worker_id', 'site_id', 'shift_id', 'created_at', 'now'] as $forbidden) {
            self::assertArrayNotHasKey($forbidden, $document);
        }
    }

    public function testNonAsciiTextIsEscapedSoTheBytesDoNotDependOnTheEncoder(): void
    {
        $correction = new CorrectionRecord(
            '11111111-2222-4333-8444-555555555555',
            '22222222-3333-4444-8555-666666666666',
            '33333333-4444-4555-8666-777777777777',
            str_repeat('a', 64),
            'rrhh@ixaya.com',
            'Marcó con el reloj del compañero: se corrige',
            Instant::fromCanonical('2026-12-13T15:00:00.000000Z'),
        );

        $canonical = (new PunchCanonicalizer())->correction($correction);

        self::assertStringContainsString(
            '"reason":"Marc\\u00f3 con el reloj del compa\\u00f1ero: se corrige"',
            $canonical,
            'los caracteres no ASCII van escapados para que los bytes no dependan del codificador',
        );
        self::assertStringNotContainsString('ñ', $canonical);
        self::assertStringContainsString('\u00f3', $canonical);
        self::assertTrue(CanonicalJson::isCanonical($canonical));
    }

    public function testFloatsAreRejectedBecauseTheyHashDifferentlyEverywhere(): void
    {
        $this->expectException(InvalidArgumentException::class);

        CanonicalJson::encode(['canon' => 'x', 'accuracy' => 0.1]);
    }

    public function testAStoredDocumentThatIsNotCanonicalIsDetected(): void
    {
        self::assertFalse(CanonicalJson::isCanonical('{"b": 1,"a":2}'));
        self::assertFalse(CanonicalJson::isCanonical('not json'));
        self::assertTrue(CanonicalJson::isCanonical('{"a":2,"b":1}'));
    }

    private function canonicalOf(\PDO $pdo, string $uid): string
    {
        $statement = $pdo->prepare('SELECT canonical FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $uid]);

        return (string) $statement->fetchColumn();
    }

    private function workerIdOf(\PDO $pdo): string
    {
        return (string) $pdo->query("SELECT uid FROM worker WHERE code = 'EMP-001'")->fetchColumn();
    }
}
