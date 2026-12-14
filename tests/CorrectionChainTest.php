<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\Ledger;
use PDOException;

/**
 * Criterio de aceptación: corregir una marca dos veces deja tres registros enlazados,
 * los tres hashes verifican y la marca original no cambió ni un byte.
 */
final class CorrectionChainTest extends LedgerTestCase
{
    public function testCorrectingTwiceLeavesThreeLinkedRecordsAndAllHashesVerify(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);

        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original, '2026-12-13T14:03:07.123456Z'));
        $originalSnapshot = $this->rowOf($original);

        $second = $this->newUid();
        $ledger->correctPunch(
            $this->punch($second, '2026-12-13T14:05:00.000000Z', 'in', $original),
            $this->newUid(),
            'supervisor@ixaya.com',
            'Llegó 14:03 y marcó hasta 14:05',
            $this->instant('2026-12-13T15:00:00.000000Z'),
        );

        $third = $this->newUid();
        $ledger->correctPunch(
            $this->punch($third, '2026-12-13T14:04:30.000000Z', 'in', $second),
            $this->newUid(),
            'rh@ixaya.com',
            'El reloj del centro iba dos minutos atrasado: se ajusta a 14:04:30',
            $this->instant('2026-12-14T09:15:00.000000Z'),
        );

        $hashOfOriginal = $this->rowOf($original)['record_hash'];
        $hashOfSecond = $this->rowOf($second)['record_hash'];
        $hashOfThird = $this->rowOf($third)['record_hash'];

        self::assertSame(3, $this->rowsIn('punch'), 'corregir crea marcas, no edita');
        self::assertSame(2, $this->rowsIn('punch_correction'));
        self::assertSame($originalSnapshot, $this->rowOf($original), 'la marca original queda intacta');

        self::assertSame($original, $this->rowOf($second)['supersedes_uid']);
        self::assertSame($second, $this->rowOf($third)['supersedes_uid']);
        self::assertSame($hashOfOriginal, $this->hashOfOriginalInCorrection($original));
        self::assertSame($hashOfSecond, $this->hashOfOriginalInCorrection($second));

        $report = (new ChainVerifier($pdo))->verifyAll();
        self::assertSame([], $report['failures'], 'ningún eslabón debe fallar la verificación');
        self::assertSame(3, $report['totals']['punches']);
        self::assertSame(2, $report['totals']['corrections']);

        foreach ($report['punches'] as $punch) {
            self::assertTrue($punch['ok'], 'la marca ' . $punch['uid'] . ' no verificó');
        }

        $verifiedHashes = array_column($report['punches'], 'record_hash');
        sort($verifiedHashes);
        $expectedHashes = [$hashOfOriginal, $hashOfSecond, $hashOfThird];
        sort($expectedHashes);
        self::assertSame($expectedHashes, $verifiedHashes, 'los tres hashes son los que quedaron en el registro');
    }

    public function testTheViewMarksTheOriginalAsCorrectedWithoutTouchingTheRow(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);

        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original));
        $replacement = $this->newUid();
        $ledger->correctPunch(
            $this->punch($replacement, '2026-12-13T14:05:00.000000Z', 'in', $original),
            $this->newUid(),
            'supervisor@ixaya.com',
            'Corrección con motivo escrito',
            $this->instant('2026-12-13T15:00:00.000000Z'),
        );

        $statement = $pdo->prepare(
            'SELECT is_corrected, superseded_by_uid, is_sealed FROM punch_status WHERE uid = :uid'
        );
        $statement->execute([':uid' => $original]);
        $status = $statement->fetch();

        self::assertTrue($status['is_corrected']);
        self::assertSame($replacement, $status['superseded_by_uid']);
        self::assertFalse($status['is_sealed']);
    }

    public function testAMarkCannotBeCorrectedTwice(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);

        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original));
        $ledger->correctPunch(
            $this->punch($this->newUid(), '2026-12-13T14:05:00.000000Z', 'in', $original),
            $this->newUid(),
            'supervisor@ixaya.com',
            'Primera corrección',
            $this->instant('2026-12-13T15:00:00.000000Z'),
        );

        // Una segunda corrección sobre la misma marca (en vez de sobre el último
        // eslabón) partiría la cadena en dos ramas: la base no lo permite.
        $this->expectException(PDOException::class);

        $replacement = new \OpenClockIn\PunchRecord(
            $this->newUid(),
            'EMP-001',
            'MTY-01',
            '2026-12-13',
            'in',
            $this->instant('2026-12-13T14:06:00.000000Z'),
            'web',
            $original,
        );
        // supersedes_uid ya está tomado por la primera marca sustituta.
        $ledger->appendPunch($replacement);
    }

    public function testACorrectionThatDoesNotPointToTheRealHashIsRejected(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);

        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original));
        $replacement = $this->newUid();
        $ledger->appendPunch(
            $this->punch($replacement, '2026-12-13T14:05:00.000000Z', 'in', $original)
        );

        $statement = $pdo->prepare(
            'INSERT INTO punch_correction
                 (uid, corrects_uid, replaces_uid, corrects_hash, author, reason, corrected_at, canonical, record_hash)
             VALUES
                 (:uid, :corrects_uid, :replaces_uid, decode(:corrects_hash, \'hex\'), :author, :reason, :corrected_at, :canonical, decode(:record_hash, \'hex\'))'
        );

        $canonical = '{"author":"supervisor@ixaya.com","canon":"openclockin/correction/v1","corrected_at":"2026-12-13T15:00:00.000000Z","correction_uid":"' . $this->newUid() . '","reason":"Hash inventado","replaces_punch_uid":"' . $replacement . '","supersedes_hash":"' . str_repeat('0', 64) . '","supersedes_punch_uid":"' . $original . '"}';

        try {
            $statement->execute([
                ':uid' => json_decode($canonical, true)['correction_uid'],
                ':corrects_uid' => $original,
                ':replaces_uid' => $replacement,
                ':corrects_hash' => str_repeat('0', 64),
                ':author' => 'supervisor@ixaya.com',
                ':reason' => 'Hash inventado',
                ':corrected_at' => '2026-12-13 15:00:00',
                ':canonical' => $canonical,
                ':record_hash' => hash('sha256', $canonical),
            ]);
            self::fail('La base aceptó una corrección que no apunta al hash de la marca');
        } catch (PDOException $e) {
            self::assertSame('23514', $e->getCode());
            self::assertStringContainsString('corrects_hash', $e->getMessage());
        }
    }

    /** @return array<string, string|null> */
    private function rowOf(string $uid): array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT uid, kind, origin, supersedes_uid, canonical, encode(record_hash, \'hex\') AS record_hash,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at
               FROM punch WHERE uid = :uid'
        );
        $statement->execute([':uid' => $uid]);
        $row = $statement->fetch();
        self::assertIsArray($row, 'la marca debe existir: ' . $uid);

        return $row;
    }

    private function hashOfOriginalInCorrection(string $correctsUid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT encode(corrects_hash, \'hex\') FROM punch_correction WHERE corrects_uid = :uid'
        );
        $statement->execute([':uid' => $correctsUid]);

        return (string) $statement->fetchColumn();
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->database->pdo()->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
