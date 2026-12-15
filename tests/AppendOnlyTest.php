<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\Ledger;
use OpenClockIn\PunchCanonicalizer;
use PDOException;

/**
 * Criterio de aceptación: intentar UPDATE y DELETE sobre punch falla con un error
 * explícito, y lo mismo con cualquier otra tabla de evidencia.
 *
 * El error que se espera es SQLSTATE 42501 (insufficient_privilege) con el texto
 * "append-only", emitido por el trigger, no por la aplicación.
 *
 * El TRUNCATE se comporta distinto según haya o no claves foráneas apuntando a la tabla, y
 * aquí se fija el comportamiento **medido**, no el que gustaría: `punch` y `seal` devuelven
 * 0A000 (feature_not_supported) sin CASCADE porque PostgreSQL resuelve la dependencia antes
 * de disparar el trigger; con CASCADE —o en tablas sin dependientes— el trigger habla y el
 * código es 42501. Ver docs/EVIDENCE.md §1.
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

    public function testTruncateOnPunchWithCascadeIsRejectedByTheTrigger(): void
    {
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->newUid()));

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec('TRUNCATE punch CASCADE'),
            'TRUNCATE',
            'punch',
        );

        self::assertSame(1, $this->rowsIn('punch'));
    }

    /**
     * Sin CASCADE la protección no viene del trigger sino de la clave foránea, y el código
     * lo dice: 0A000. El documento prometía 42501 y era falso; aquí queda el medido.
     */
    public function testTruncateOnPunchWithoutCascadeIsRejectedByTheForeignKey(): void
    {
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->newUid()));

        $exception = $this->expectSqlState('0A000', fn () => $this->database->pdo()->exec('TRUNCATE punch'));

        self::assertStringContainsString('foreign key constraint', $exception->getMessage());
        self::assertStringContainsString('punch_correction', $exception->getMessage());
        self::assertSame(1, $this->rowsIn('punch'), 'la marca sigue ahí');
    }

    public function testTruncateOnSealWithoutCascadeIsRejectedByTheForeignKey(): void
    {
        $exception = $this->expectSqlState('0A000', fn () => $this->database->pdo()->exec('TRUNCATE seal'));

        self::assertStringContainsString('seal_refresh', $exception->getMessage());
    }

    public function testTruncateOnTablesNobodyReferencesIsRejectedByTheTrigger(): void
    {
        foreach (['punch_correction', 'seal_refresh', 'evidence_bundle'] as $table) {
            $this->expectAppendOnlyViolation(
                fn () => $this->database->pdo()->exec('TRUNCATE ' . $table),
                'TRUNCATE',
                $table,
            );
        }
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

    /**
     * `occurred_at` es el cuándo de la marca y va dentro del documento: cambiarlo por UPDATE
     * ya estaba prohibido como cualquier otra mutación.
     */
    public function testUpdatingOccurredAtIsRejectedLikeAnyOtherMutation(): void
    {
        $punchUid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($punchUid));

        $this->expectAppendOnlyViolation(
            fn () => $this->database->pdo()->exec(
                "UPDATE punch SET occurred_at = '2026-12-13 09:00:00+00' WHERE uid = '{$punchUid}'"
            ),
            'UPDATE',
            'punch',
        );

        self::assertSame('2026-12-13T14:03:07.123456Z', $this->occurredAtOf($punchUid));
    }

    /**
     * La vía que faltaba: un `COPY` no es un UPDATE, es un INSERT masivo, y el trigger tiene
     * que morder igual. Antes de la migración 0003 esta fila entraba (columna a una hora y
     * documento a otra) y sólo el verificador la veía después.
     *
     * El COPY lo lanza `psql` y no `PDO::pgsqlCopyFromArray`, medido: con este PHP, si el
     * trigger rechaza la fila en mitad del COPY, PDO se queda girando (CPU al 100 %) y el
     * servidor esperando datos que no llegan — el test no falla, se cuelga para siempre. Un
     * cliente real como psql devuelve el error y sale con código distinto de 0, que es lo que
     * aquí se comprueba.
     */
    public function testCopyWithAnotherInstantIsRejectedByTheCanonicalTrigger(): void
    {
        $psql = self::psql();
        if ($psql === null) {
            self::markTestSkipped('no hay psql en PATH ni en PSQL: sin cliente real no se puede probar el COPY');
        }

        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        $canonical = (new PunchCanonicalizer())->punch($this->punch($uid));

        $sql = "COPY punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash) FROM STDIN;\n"
            . implode("\t", [
                $uid,
                $this->codeUid('worker', 'EMP-001'),
                $this->codeUid('site', 'MTY-01'),
                '2026-12-13',
                'in',
                '2026-12-13 14:03:09.000000',
                'web',
                $canonical,
                '\\\\x' . hash('sha256', $canonical),
            ]) . "\n\\.\n";

        $result = $this->runPsql($psql, $sql);

        self::assertNotSame(0, $result['exit'], 'el COPY no puede pasar: ' . $result['output']);
        self::assertStringContainsString('occurred_at', $result['output']);
        self::assertStringContainsString('ERROR', $result['output']);
        self::assertSame(0, $this->rowsIn('punch'), 'la fila no entró');
    }

    /** Tampoco por una función: los triggers se disparan venga el INSERT de donde venga. */
    public function testAFunctionThatInsertsAnotherInstantIsRejectedToo(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        $canonical = (new PunchCanonicalizer())->punch($this->punch($uid));

        $pdo->exec(<<<'SQL'
            CREATE FUNCTION openclockin_test_insert_punch(
                p_uid uuid, p_canonical text, p_hash text, p_occurred_at timestamptz
            ) RETURNS void LANGUAGE plpgsql AS $fn$
            BEGIN
                INSERT INTO punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash)
                SELECT p_uid, w.uid, s.uid, '2026-12-13', 'in', p_occurred_at, 'web',
                       p_canonical, decode(p_hash, 'hex')
                  FROM worker w, site s
                 WHERE w.code = 'EMP-001' AND s.code = 'MTY-01';
            END;
            $fn$
            SQL);

        $statement = $pdo->prepare(
            'SELECT openclockin_test_insert_punch(:uid, :canonical, :hash, :occurred_at)'
        );

        $exception = $this->expectSqlState('23514', fn () => $statement->execute([
            ':uid' => $uid,
            ':canonical' => $canonical,
            ':hash' => hash('sha256', $canonical),
            ':occurred_at' => '2026-12-13 14:03:09+00',
        ]));

        self::assertStringContainsString('occurred_at', $exception->getMessage());
        self::assertSame(0, $this->rowsIn('punch'));
    }

    /**
     * Y si se apagan los triggers (dueño de la tabla o superusuario pueden), la segunda línea
     * —el verificador— lo denuncia en vez de dejar pasar la mentira.
     */
    public function testTheVerifierCatchesAnInstantChangedWithTheTriggersDisabled(): void
    {
        $pdo = $this->database->pdo();
        $punchUid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($punchUid));

        $this->withTriggersDisabled(
            'punch',
            ['punch_append_only', 'punch_verify_canonical'],
            function () use ($pdo, $punchUid): void {
                $pdo->exec("UPDATE punch SET occurred_at = '2026-12-13 09:00:00+00' WHERE uid = '{$punchUid}'");
            },
        );

        self::assertSame('2026-12-13T09:00:00.000000Z', $this->occurredAtOf($punchUid), 'la columna cambió');

        $report = (new ChainVerifier($pdo))->verifyAll();

        self::assertNotSame([], $report['failures']);
        self::assertStringContainsString('documento', implode("\n", $report['failures']));
        self::assertFalse($report['punches'][0]['ok']);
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

    /**
     * Fija el SQLSTATE exacto de un rechazo que no viene del trigger (por ejemplo, la clave
     * foránea que se resuelve antes en un TRUNCATE, o el trigger del documento canónico).
     */
    private function expectSqlState(string $sqlState, callable $operation): PDOException
    {
        try {
            $operation();
        } catch (PDOException $e) {
            self::assertSame($sqlState, $e->getCode(), 'salida real: ' . $e->getMessage());

            return $e;
        }

        self::fail('La base aceptó la operación; se esperaba SQLSTATE ' . $sqlState);
    }

    /** Ruta de un `psql` real, o null si no hay ninguno. */
    private static function psql(): ?string
    {
        $candidates = [
            getenv('PSQL') ?: '',
            '/opt/data/tools/pg19/bin/psql',
        ];
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $directory) {
            $candidates[] = rtrim($directory, '/') . '/psql';
        }
        foreach ($candidates as $candidate) {
            if ($candidate !== '' && is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Ejecuta SQL por `psql` contra la base desechable del test, con ON_ERROR_STOP y un tope
     * de tiempo: si el cliente se colgara, el test falla en vez de quedarse esperando.
     *
     * @return array{exit: int, output: string}
     */
    private function runPsql(string $psql, string $sql): array
    {
        $command = [$psql, '-X', '-q', '-v', 'ON_ERROR_STOP=1', '-d', $this->database->name, '-f', '-'];
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGCONNECT_TIMEOUT' => '10',
        ], static fn (string $value): bool => $value !== '');

        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar psql');

        fwrite($pipes[0], $sql);
        fclose($pipes[0]);

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }

    private function occurredAtOf(string $uid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')
               FROM punch WHERE uid = :uid'
        );
        $statement->execute([':uid' => $uid]);

        return (string) $statement->fetchColumn();
    }

    /** uuid de worker o site a partir de su código, para armaduras de COPY. */
    private function codeUid(string $table, string $code): string
    {
        if (! in_array($table, ['worker', 'site'], true)) {
            self::fail('Tabla no permitida en el test: ' . $table);
        }

        $statement = $this->database->pdo()->prepare(
            sprintf('SELECT uid FROM %s WHERE code = :code', $table)
        );
        $statement->execute([':code' => $code]);

        return (string) $statement->fetchColumn();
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
