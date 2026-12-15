<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Db;
use OpenClockIn\Ledger;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\SealRecord;
use OpenClockIn\Seal\SealQueue;
use OpenClockIn\Tests\Support\TimestampFixture;
use PDO;

/**
 * La cola por dentro: el trabajo nace con la marca, reclamarlo es exclusivo, los reintentos
 * tienen ritmo y sellar dos veces no rompe nada.
 */
final class SealQueueTest extends LedgerTestCase
{
    public function testTheJobIsBornWithTheMarkInTheSameTransaction(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();

        $pdo->beginTransaction();
        (new Ledger($pdo))->appendPunch($this->punch($uid));
        self::assertSame(1, $this->jobs(), 'el trabajo entra con la marca, dentro de la misma transacción');
        $pdo->rollBack();

        self::assertSame(0, $this->rows('punch'), 'la marca no entró');
        self::assertSame(0, $this->jobs(), 'y el trabajo tampoco: no quedan huérfanos ni colas fantasma');
    }

    public function testTwoWorkersNeverTakeTheSameJob(): void
    {
        $pdo = $this->database->pdo();
        for ($mark = 0; $mark < 3; $mark++) {
            (new Ledger($pdo))->appendPunch($this->punch($this->newUid()));
        }

        $other = Db::connect(
            host: getenv('PGHOST') ?: '127.0.0.1',
            port: (int) (getenv('PGPORT') ?: 5432),
            user: getenv('PGUSER') ?: null,
            password: getenv('PGPASSWORD') ?: null,
            database: $this->database->name,
        );

        $mine = new SealQueue($pdo);
        $theirs = new SealQueue($other);

        $pdo->beginTransaction();
        $first = $mine->claim(1);
        $second = $theirs->claim(1);

        self::assertCount(1, $first);
        self::assertCount(1, $second, 'el segundo worker se lleva otro trabajo, no espera al primero');
        self::assertNotSame($first[0]['uid'], $second[0]['uid'], 'nunca el mismo trabajo');

        $pdo->rollBack();
    }

    public function testTheWaitingGrowsAndThenStopsGrowing(): void
    {
        self::assertSame([1, 5, 30, 300, 1800], SealQueue::BACKOFF_SECONDS);

        $expected = [1, 5, 30, 300, 1800, 1800, 1800];
        foreach ($expected as $index => $seconds) {
            self::assertSame($seconds, SealQueue::backoffFor($index + 1), 'intento ' . ($index + 1));
        }
    }

    public function testAFailedJobWaitsItsTurnAndComesBack(): void
    {
        $pdo = $this->database->pdo();
        (new Ledger($pdo))->appendPunch($this->punch($this->newUid()));
        $queue = new SealQueue($pdo);

        $job = $queue->claim(1)[0];
        $queue->markFailed($job['uid'], $job['attempts'], 'el PSC no contesta');

        self::assertSame([], $queue->claim(1), 'el primer reintento espera un segundo');

        usleep(1_200_000);
        $again = $queue->claim(1);

        self::assertCount(1, $again);
        self::assertSame($job['uid'], $again[0]['uid']);
        self::assertSame(2, $again[0]['attempts'], 'el contador de intentos se lleva en la cola, no en la marca');
    }

    public function testAPermanentFailureWaitsForAPersonInsteadOfTheClock(): void
    {
        $pdo = $this->database->pdo();
        (new Ledger($pdo))->appendPunch($this->punch($this->newUid()));
        $queue = new SealQueue($pdo);

        $job = $queue->claim(1)[0];
        $queue->markFailed($job['uid'], $job['attempts'], 'rechazo por política', true);

        self::assertSame([], $queue->claim(1), 'lo que no se arregla reintentando no se reintenta');

        $status = $queue->status();
        self::assertSame(1, $status['review']);
        self::assertSame(0, $status['waiting']);
        self::assertSame('rechazo por política', $status['last_errors'][0]['error']);
    }

    /**
     * El cinturón: si el proceso murió después de recibir el token y antes de guardarlo, el
     * reintento pide otro y la `UNIQUE seal_one_per_punch` decide. Eso no es un fallo.
     */
    public function testSealingTwiceIsNotAnErrorAndLeavesOneSeal(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        $hash = (new Ledger($pdo))->appendPunch($this->punch($uid));
        $queue = new SealQueue($pdo);

        $job = $queue->claim(1)[0];
        $queue->markSealed($job['uid'], $this->seal($uid, $hash, TimestampFixture::punchToken()));

        // Segundo intento del mismo trabajo (como si el primer proceso hubiera muerto sin
        // cerrar la fila) con otro token: no puede duplicar ni lanzar.
        $queue->markSealed($job['uid'], $this->seal($uid, $hash, TimestampFixture::refreshToken()));

        self::assertSame(1, $this->rows('seal'), 'una constancia por marca, la primera que entró');
        self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state <> 'sealed'")->fetchColumn());
    }

    public function testTheStatusSaysWhatIsMissingAndHowOldTheOldestIs(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $queue = new SealQueue($pdo);

        $old = $this->punch($this->newUid(), '2026-12-13T14:03:07.123456Z');
        $sealed = $this->punch($this->newUid(), '2026-12-13T14:10:00.000000Z');
        $review = $this->punch($this->newUid(), '2026-12-13T14:20:00.000000Z');

        $ledger->appendPunch($old);
        $sealedHash = $ledger->appendPunch($sealed);
        $ledger->appendPunch($review);

        $first = $queue->claim(3);
        self::assertCount(3, $first);

        foreach ($first as $job) {
            if ($job['punch_uid'] === $sealed->uid) {
                $queue->markSealed($job['uid'], $this->seal($sealed->uid, $sealedHash, TimestampFixture::punchToken()));
            } elseif ($job['punch_uid'] === $review->uid) {
                $queue->markFailed($job['uid'], 1, 'política rechazada', true);
            } else {
                $queue->markFailed($job['uid'], 1, 'conexión rechazada');
            }
        }

        $status = $queue->status();

        self::assertSame(1, $status['sealed']);
        self::assertSame(1, $status['failed']);
        self::assertSame(1, $status['review']);
        self::assertSame(1, $status['waiting'], 'lo pendiente es lo que no está sellado ni en revisión');
        self::assertSame(0, $status['over_cap']);
        self::assertSame(0, $status['orphans']);
        self::assertSame('2026-12-13T14:03:07.123456Z', $status['oldest_pending_occurred_at']);
        self::assertGreaterThan(0, (int) $status['oldest_pending_age_seconds'], 'la edad se mide contra now() de la base');
    }

    public function testAMarkWithoutAJobIsReportedAsAnOrphan(): void
    {
        $pdo = $this->database->pdo();
        $record = $this->punch($this->newUid());
        $canonical = (new PunchCanonicalizer())->punch($record);

        // Insertada saltándose el libro: es lo que haría un importador casero o un `psql` a mano.
        $pdo->prepare(
            'INSERT INTO punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash)
             SELECT :uid, w.uid, s.uid, :shift_date, :kind, :occurred_at, :origin, :canonical, decode(:hash, \'hex\')
               FROM worker w, site s WHERE w.code = :worker AND s.code = :site'
        )->execute([
            ':uid' => $record->uid,
            ':shift_date' => $record->shiftDate,
            ':kind' => $record->kind,
            ':occurred_at' => '2026-12-13 14:03:07.123456',
            ':origin' => $record->origin,
            ':canonical' => $canonical,
            ':hash' => hash('sha256', $canonical),
            ':worker' => $record->workerCode,
            ':site' => $record->siteCode,
        ]);

        $status = (new SealQueue($pdo))->status();

        self::assertSame(1, $status['orphans'], 'una marca sin constancia y sin cola no se sellaría nunca');
    }

    public function testTheCapIsReportedButTheMarkIsNotAbandoned(): void
    {
        $pdo = $this->database->pdo();
        (new Ledger($pdo))->appendPunch($this->punch($this->newUid()));
        $queue = new SealQueue($pdo, maxAttempts: 2);

        $job = $queue->claim(1)[0];
        $queue->markFailed($job['uid'], 1, 'caída');
        self::assertSame(0, $queue->status()['over_cap'], 'un intento de dos todavía no toca el tope');

        usleep(1_200_000);
        $job = $queue->claim(1)[0];
        $queue->markFailed($job['uid'], $job['attempts'], 'caída');

        $status = $queue->status();
        self::assertSame(1, $status['over_cap'], 'llegó al tope: hay que avisar');
        self::assertSame(1, $status['failed']);
        self::assertSame(
            0,
            (int) $pdo->query('SELECT count(*) FROM seal_job WHERE permanent')->fetchColumn(),
            'llegar al tope no abandona la marca: sigue en cola, cada media hora',
        );
    }

    private function seal(string $punchUid, string $hash, string $token): SealRecord
    {
        return new SealRecord(
            punchUid: $punchUid,
            tokenDer: $token,
            messageImprintHex: $hash,
            policyOid: '1.2.3.4.1',
            serialNumber: '1',
            genTime: $this->instant('2026-12-13T14:03:08.000000Z'),
        );
    }

    private function jobs(): int
    {
        return $this->rows('seal_job');
    }

    private function rows(string $table): int
    {
        return (int) $this->database->pdo()->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
