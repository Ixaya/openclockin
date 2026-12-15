<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\ChainVerifier;
use OpenClockIn\Correccion;
use OpenClockIn\CorreccionRechazada;
use OpenClockIn\Ledger;
use OpenClockIn\Role;

/**
 * Criterio de aceptación de la pieza 8, medido en el dominio (sin HTTP):
 *
 *  · corregir una marca deja tres registros enlazados —la original, la que la sustituye y
 *    la corrección— y la cadena sigue verificando, también con `bin/verify-chain`;
 *  · el motivo es obligatorio y se guarda tal como se escribió (sin normalizar a NFC);
 *  · el autor es la cuenta de la sesión;
 *  · un trabajador no corrige marcas, ni siquiera las suyas;
 *  · sólo se corrige el último eslabón de la cadena.
 */
final class CorreccionTest extends LedgerTestCase
{
    private const MOTIVO = 'Llegó 14:03 y marcó hasta 14:05';

    public function testCorrectingOneMarkLeavesThreeLinkedRecordsAndTheChainVerifies(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);

        $original = $this->newUid();
        $ledger->appendPunch($this->punch($original));
        $before = $this->rowOf($original);

        $result = (new Correccion($pdo))->corregir(
            $this->supervisor(),
            $original,
            'entrada',
            '14:03',
            self::MOTIVO,
        );

        // Tres registros: la marca original, la marca que la sustituye y la corrección.
        self::assertSame(2, $this->rowsIn('punch'), 'corregir crea una marca, no edita la que había');
        self::assertSame(1, $this->rowsIn('punch_correction'));
        self::assertSame($original, $result['corrige_a']);
        self::assertSame($before, $this->rowOf($original), 'la marca corregida no cambia ni un byte');

        $replacement = $this->info($result['uid']);
        self::assertSame($original, $replacement['supersedes_uid'], 'la nueva marca declara a cuál sustituye');
        self::assertSame('EMP-001', $replacement['worker_code']);
        self::assertSame('MTY-01', $replacement['site_code']);
        self::assertSame('2026-12-13', $replacement['shift_date'], 'una corrección no traslada la marca de día');
        self::assertSame('in', $replacement['kind']);
        self::assertSame('14:03', $replacement['local_hour'], 'la hora corregida es la del centro de trabajo');

        $report = (new ChainVerifier($pdo))->verifyAll();
        self::assertSame([], $report['failures'], 'ningún eslabón debe fallar la verificación');
        self::assertSame(2, $report['totals']['punches']);
        self::assertSame(1, $report['totals']['corrections']);

        $command = $this->runVerifyChain();
        self::assertSame(0, $command['exit'], 'salida de bin/verify-chain: ' . $command['output']);
        self::assertStringContainsString('0 fallos', $command['output']);
    }

    public function testACorrectionWithoutAReasonIsRejectedAndWritesNothing(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        foreach (['', '   ', "\n\t ", 'sí'] as $motivo) {
            try {
                (new Correccion($pdo))->corregir($this->supervisor(), $original, 'entrada', '14:03', $motivo);
                self::fail('un motivo vacío o de dos letras no puede entrar: ' . var_export($motivo, true));
            } catch (CorreccionRechazada $e) {
                self::assertSame(CorreccionRechazada::BAD_REASON, $e->reason);
            }
        }

        self::assertSame(1, $this->rowsIn('punch'), 'sin motivo no se escribe ninguna marca');
        self::assertSame(0, $this->rowsIn('punch_correction'));
    }

    public function testTheReasonIsStoredAsWrittenWithoutNormalisingToNfc(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        // La "ó" va en dos piezas (o + acento combinante U+0301), no en la forma compuesta.
        // Es la decisión documentada en docs/EVIDENCE.md §3: normalizar ataría el hash de la
        // corrección a que el servidor que recalcule tenga ext-intl.
        $descompuesto = "No marc\u{00F3} a las 14:05 sino a las 14:03: lleg\u{006F}\u{0301} tarde";
        $compuesto = "No marc\u{00F3} a las 14:05 sino a las 14:03: lleg\u{00F3} tarde";
        self::assertNotSame($compuesto, $descompuesto, 'los dos textos no son los mismos bytes');

        (new Correccion($pdo))->corregir($this->supervisor(), $original, 'entrada', '14:03', $descompuesto);

        self::assertSame($descompuesto, $this->reasonOf($original), 'el motivo se guarda tal como se escribió');
        self::assertStringContainsString(
            'llego\u0301 tarde',
            $this->correctionCanonicalOf($original),
            'el documento canónico escapa el acento combinante tal cual llegó, no lo compone',
        );
    }

    public function testAMarkCannotBeCorrectedTwiceThroughTheApplication(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        $correccion = new Correccion($pdo);
        $first = $correccion->corregir($this->supervisor(), $original, 'entrada', '14:03', self::MOTIVO);

        try {
            $correccion->corregir($this->supervisor(), $original, 'entrada', '14:02', 'Otra corrección del mismo original');
            self::fail('la base prohíbe corregir dos veces la misma marca: la aplicación no debe ni intentarlo');
        } catch (CorreccionRechazada $e) {
            self::assertSame(CorreccionRechazada::ALREADY_CORRECTED, $e->reason);
        }

        self::assertSame(2, $this->rowsIn('punch'));
        self::assertSame(1, $this->rowsIn('punch_correction'));
        self::assertSame($first['uid'], $this->info($original)['superseded_by']);
    }

    public function testTheLastLinkOfTheChainIsTheOneThatGetsCorrected(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        $correccion = new Correccion($pdo);
        $second = $correccion->corregir($this->supervisor(), $original, 'entrada', '14:03', self::MOTIVO);
        $third = $correccion->corregir(
            $this->supervisor(),
            $second['uid'],
            'entrada',
            '14:04',
            'El reloj del centro iba dos minutos atrasado: se ajusta a 14:04',
        );

        self::assertSame(3, $this->rowsIn('punch'));
        self::assertSame(2, $this->rowsIn('punch_correction'));
        self::assertSame($second['uid'], $this->info($third['uid'])['supersedes_uid']);

        $report = (new ChainVerifier($pdo))->verifyAll();
        self::assertSame([], $report['failures']);
        self::assertSame(2, $report['totals']['corrections']);
    }

    public function testTheAuthorRecordedIsTheAccountOfTheSession(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        (new Correccion($pdo))->corregir($this->supervisor(), $original, 'entrada', '14:03', self::MOTIVO);

        self::assertSame('supervisora@ixaya.test', $this->authorOf($original));
    }

    public function testAWorkerCannotCorrectEvenTheirOwnMarks(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));

        $worker = new Actor('00000000-0000-4000-8000-000000000001', 'EMP-001', Role::Worker, 'EMP-001');

        try {
            (new Correccion($pdo))->corregir($worker, $original, 'entrada', '14:03', self::MOTIVO);
            self::fail('un trabajador no corrige marcas');
        } catch (AccessDenied $e) {
            self::assertStringContainsString('Sólo supervisión y administración', $e->getMessage());
        }

        self::assertSame(1, $this->rowsIn('punch'));
        self::assertSame(0, $this->rowsIn('punch_correction'));
    }

    public function testTheWrongTimeOrAnUnknownMarkIsRejectedBeforeTouchingTheLedger(): void
    {
        $pdo = $this->database->pdo();
        $original = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($original));
        $correccion = new Correccion($pdo);

        $cases = [
            [CorreccionRechazada::BAD_TIME, $original, 'entrada', '25:00'],
            [CorreccionRechazada::BAD_TIME, $original, 'entrada', '14:3'],
            [CorreccionRechazada::UNKNOWN_KIND, $original, 'merienda', '14:03'],
            [CorreccionRechazada::UNKNOWN_MARK, 'no-es-un-uuid', 'entrada', '14:03'],
            [CorreccionRechazada::UNKNOWN_MARK, $this->newUid(), 'entrada', '14:03'],
        ];

        foreach ($cases as [$expected, $marca, $tipo, $hora]) {
            try {
                $correccion->corregir($this->supervisor(), $marca, $tipo, $hora, self::MOTIVO);
                self::fail('tenía que rechazarse con ' . $expected . ': ' . $tipo . ' ' . $hora);
            } catch (CorreccionRechazada $e) {
                self::assertSame($expected, $e->reason);
            }
        }

        self::assertSame(1, $this->rowsIn('punch'));
        self::assertSame(0, $this->rowsIn('punch_correction'));
    }

    private function supervisor(): Actor
    {
        return new Actor('00000000-0000-4000-8000-000000000002', 'supervisora@ixaya.test', Role::Supervisor, 'EMP-002');
    }

    private function rowsIn(string $table): int
    {
        return (int) $this->database->pdo()->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }

    /**
     * @return array{worker_code: string, site_code: string, shift_date: string, local_hour: string, kind: string, origin: string, supersedes_uid: string|null, canonical: string, record_hash: string, occurred_at: string, superseded_by: string|null}
     */
    private function info(string $uid): array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT w.code AS worker_code, s.code AS site_code,
                    to_char(p.shift_date, \'YYYY-MM-DD\') AS shift_date,
                    to_char(p.occurred_at AT TIME ZONE s.timezone, \'HH24:MI\') AS local_hour,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    p.kind, p.origin, p.supersedes_uid, p.canonical,
                    encode(p.record_hash, \'hex\') AS record_hash,
                    c.replaces_uid AS superseded_by
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
               LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
              WHERE p.uid = :uid'
        );
        $statement->execute([':uid' => $uid]);
        $row = $statement->fetch();
        self::assertIsArray($row, 'la marca tenía que existir: ' . $uid);

        return $row;
    }

    /**
     * Las columnas de la propia fila de la marca, sin nada derivado: es lo que permite
     * comprobar que corregir no cambió la fila original (el estado «corregida» se lee de
     * `punch_correction`, no de aquí).
     *
     * @return array<string, string|null>
     */
    private function rowOf(string $uid): array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT uid, kind, origin, supersedes_uid, canonical,
                    encode(record_hash, \'hex\') AS record_hash,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at
               FROM punch WHERE uid = :uid'
        );
        $statement->execute([':uid' => $uid]);
        $row = $statement->fetch();
        self::assertIsArray($row, 'la marca tenía que existir: ' . $uid);

        return $row;
    }

    private function reasonOf(string $correctsUid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT reason FROM punch_correction WHERE corrects_uid = :uid'
        );
        $statement->execute([':uid' => $correctsUid]);

        return (string) $statement->fetchColumn();
    }

    private function correctionCanonicalOf(string $correctsUid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT canonical FROM punch_correction WHERE corrects_uid = :uid'
        );
        $statement->execute([':uid' => $correctsUid]);

        return (string) $statement->fetchColumn();
    }

    private function authorOf(string $correctsUid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT author FROM punch_correction WHERE corrects_uid = :uid'
        );
        $statement->execute([':uid' => $correctsUid]);

        return (string) $statement->fetchColumn();
    }

    /** @return array{exit: int, output: string} */
    private function runVerifyChain(): array
    {
        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'],
            $descriptors,
            $pipes,
            dirname(__DIR__),
            $environment,
        );
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-chain');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }
}
