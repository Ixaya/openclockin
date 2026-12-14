<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Ledger;
use PDOException;

/**
 * Criterio de aceptación: intentar UPDATE y DELETE sobre punch falla con un error
 * explícito, y lo mismo con cualquier otra tabla de evidencia.
 *
 * El error que se espera es SQLSTATE 42501 (insufficient_privilege) con el texto
 * "append-only", emitido por el trigger, no por la aplicación.
 */
final class AppendOnlyTest extends LedgerTestCase
{
    public function testUpdateOnPunchIsRejected(): void
    {
        $punchUid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($punchUid));

        $exception = $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec(
                "UPDATE punch SET kind = 'out' WHERE uid = '{$punchUid}'"
            ),
            'UPDATE',
            'punch',
        );

        self::assertStringContainsString('append-only', $exception->getMessage());
        self::assertSame('in', $this->kindOf($punchUid), 'la marca sigue intacta después del intento');
    }

    public function testDeleteOnPunchIsRejected(): void
    {
        $punchUid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($punchUid));

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec("DELETE FROM punch WHERE uid = '{$punchUid}'"),
            'DELETE',
            'punch',
        );

        self::assertSame('in', $this->kindOf($punchUid), 'la marca no se borró');
    }

    public function testTruncateOnPunchIsRejected(): void
    {
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->newUid()));

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec('TRUNCATE punch CASCADE'),
            'TRUNCATE',
            'punch',
        );

        self::assertSame(1, $this->rowsIn('punch'));
    }

    public function testCorrectionCannotBeEditedOrDeleted(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original));

        $replacement = $this->punch($this->newUid(), '2026-12-13T14:05:00.000000Z', 'in', $original);
        $correctionUid = $this->newUid();
        $ledger->correctPunch(
            $replacement,
            $correctionUid,
            'supervisor@ixaya.com',
            'Marcó al llegar, no a las 8:00',
            $this->instant('2026-12-13T15:00:00.000000Z'),
        );

        $this->expectAppendOnlyViolation(
            fn () => $pdo->exec("UPDATE punch_correction SET reason = 'otra cosa' WHERE uid = '{$correctionUid}'"),
            'UPDATE',
            'punch_correction',
        );

        $this->expectAppendOnlyViolation(
            fn () => $pdo->exec("DELETE FROM punch_correction WHERE uid = '{$correctionUid}'"),
            'DELETE',
            'punch_correction',
        );
    }

    public function testSealsAreImmutable(): void
    {
        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec('TRUNCATE seal CASCADE'),
            'TRUNCATE',
            'seal',
        );

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec('TRUNCATE seal_refresh CASCADE'),
            'TRUNCATE',
            'seal_refresh',
        );

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec('TRUNCATE evidence_bundle CASCADE'),
            'TRUNCATE',
            'evidence_bundle',
        );
    }

    public function testTheErrorComesFromTheDatabaseAndNotFromTheApplication(): void
    {
        $punchUid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($punchUid));

        // Se consulta la base directamente, sin pasar por la clase Ledger.
        try {
            $this->database->pdo()->prepare('UPDATE punch SET origin = :origin WHERE uid = :uid')
                ->execute([':origin' => 'api', ':uid' => $punchUid]);
            self::fail('La base aceptó un UPDATE sobre punch');
        } catch (PDOException $e) {
            self::assertSame('42501', $e->getCode());
            self::assertStringContainsString('append-only', $e->getMessage());
            self::assertStringContainsString('punch', $e->getMessage());
        }

        $statement = $this->database->pdo()->prepare(
            'SELECT origin FROM punch WHERE uid = :uid'
        );
        $statement->execute([':uid' => $punchUid]);
        self::assertSame('web', $statement->fetchColumn());
    }

    private function expectAppendOnlyViolation(callable $operation, string $operationName, string $table): PDOException
    {
        try {
            $operation();
        } catch (PDOException $e) {
            self::assertSame('42501', $e->getCode(), 'el SQLSTATE debe ser insufficient_privilege');
            self::assertStringContainsString('append-only', $e->getMessage());
            self::assertStringContainsString($operationName, $e->getMessage());
            self::assertStringContainsString($table, $e->getMessage());

            return $e;
        }

        self::fail(sprintf('La base aceptó %s sobre %s', $operationName, $table));
    }

    private function kindOf(string $uid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT kind FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $uid]);

        return (string) $statement->fetchColumn();
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->database->pdo()->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
