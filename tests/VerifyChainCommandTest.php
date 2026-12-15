<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Ledger;
use OpenClockIn\SealRecord;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * Criterio de aceptación: el comando de verificación de la cadena completa se ejecuta
 * de verdad, sobre una base real, y devuelve 0 cuando todo cuadra y 1 cuando no.
 */
final class VerifyChainCommandTest extends LedgerTestCase
{
    public function testTheCommandVerifiesTheWholeChainAndExitsZero(): void
    {
        $expected = TimestampFixture::expected();
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->fixturePunch());
        $ledger->recordSeal(new SealRecord(
            punchUid: (string) $expected['punch']['uid'],
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: (string) $expected['seal']['message_imprint'],
            policyOid: (string) $expected['seal']['policy_oid'],
            serialNumber: (string) $expected['seal']['serial_number'],
            genTime: $this->instant((string) $expected['seal']['gen_time']),
        ));

        $result = $this->runCommand(['--json']);

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        /** @var array<string, mixed> $report */
        $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([], $report['failures']);
        self::assertSame(1, $report['totals']['punches']);
        self::assertSame(1, $report['totals']['seals']);
        self::assertSame('ok', $report['punches'][0]['seal']['openssl']);
    }

    public function testTheCommandReportsAHumanReadableChain(): void
    {
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($this->newUid()));

        $result = $this->runCommand([]);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('verificación de la cadena de evidencia', $result['output']);
        self::assertStringContainsString('hash', $result['output']);
        self::assertStringContainsString('sin constancia', $result['output']);
        self::assertStringContainsString('0 fallos', $result['output']);
    }

    public function testTheCommandExitsOneWhenSomethingDoesNotVerify(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $ledger->appendPunch($this->punch($this->newUid()));

        // Fila insertada saltándose el registro y con el trigger del documento apagado: el
        // documento canónico declara otro instante que la columna. Con los triggers en pie la
        // base ya no deja entrar esa fila (migración 0003), así que aquí se apagan para
        // ejercitar la segunda línea de defensa, que es este comando.
        $tamperedUid = $this->newUid();
        $canonical = (new \OpenClockIn\PunchCanonicalizer())->punch(new \OpenClockIn\PunchRecord(
            $tamperedUid,
            'EMP-001',
            'MTY-01',
            '2026-12-13',
            'in',
            $this->instant('2026-12-13T14:00:00.000000Z'),
            'web',
        ));

        $this->withTriggersDisabled('punch', ['punch_verify_canonical'], function () use ($pdo, $tamperedUid, $canonical): void {
            $statement = $pdo->prepare(
                'INSERT INTO punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash)
                 SELECT :uid, w.uid, s.uid, :shift_date, :kind, :occurred_at, :origin, :canonical, decode(:record_hash, \'hex\')
                   FROM worker w, site s WHERE w.code = :worker_code AND s.code = :site_code'
            );
            $statement->execute([
                ':uid' => $tamperedUid,
                ':shift_date' => '2026-12-13',
                ':kind' => 'in',
                ':occurred_at' => '2026-12-13 14:10:00',
                ':origin' => 'web',
                ':canonical' => $canonical,
                ':record_hash' => hash('sha256', $canonical),
                ':worker_code' => 'EMP-001',
                ':site_code' => 'MTY-01',
            ]);
        });

        $result = $this->runCommand([]);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('FALLOS', $result['output']);
    }

    /**
     * Hallazgo 3 a nivel de comando: se retoca la política del sello en la columna, la firma
     * del token sigue válida, y el comando sale con 1 nombrando el campo.
     */
    public function testTheCommandExitsOneAndNamesTheSealFieldThatLies(): void
    {
        $pdo = $this->database->pdo();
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
        ));

        $sealUid = (string) $pdo->query('SELECT uid FROM seal LIMIT 1')->fetchColumn();
        $this->withTriggersDisabled('seal', ['seal_append_only'], function () use ($pdo, $sealUid): void {
            $pdo->exec("UPDATE seal SET policy_oid = '1.2.3.4.99' WHERE uid = '{$sealUid}'");
        });

        $result = $this->runCommand(['--json']);

        self::assertSame(1, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('sello·política', $result['output']);
        self::assertStringContainsString('1.2.3.4.99', $result['output']);
        self::assertStringContainsString('1.2.3.4.1', $result['output']);
    }

    /** @param list<string> $arguments @return array{exit: int, output: string} */
    private function runCommand(array $arguments): array
    {
        $command = array_merge(
            [PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'],
            $arguments,
        );

        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_TSA_CAFILE' => TimestampFixture::caFile(),
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-chain');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'output' => (string) $output];
    }

    private function fixturePunch(): \OpenClockIn\PunchRecord
    {
        /** @var array<string, string> $punch */
        $punch = TimestampFixture::expected()['punch'];

        return new \OpenClockIn\PunchRecord(
            $punch['uid'],
            $punch['worker_code'],
            $punch['site_code'],
            $punch['shift_date'],
            $punch['kind'],
            $this->instant($punch['occurred_at']),
            $punch['origin'],
        );
    }

    private function canonicalOf(\OpenClockIn\PunchRecord $punch): string
    {
        return (new \OpenClockIn\PunchCanonicalizer())->punch($punch);
    }
}
