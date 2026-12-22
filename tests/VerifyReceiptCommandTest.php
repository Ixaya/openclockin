<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Ledger;
use OpenClockIn\SealRecord;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * Criterio de aceptación de la pieza 6, medido: el recibo que emite el libro se verifica en
 * otra máquina con `bin/verify-receipt` **sin base de datos y sin red**.
 *
 * El proceso hijo se lanza sin `DATABASE_URL` y con `PGPORT=1` a propósito: si el comando
 * tocara PostgreSQL, no podría verificar nada. Y un byte cambiado tiene que salir 1.
 *
 * La base que sí se usa aquí es la del test, sólo para **emitir** el recibo con el libro real
 * (`Ledger::issueEvidenceBundle()`), que es la misma función que sirve el endpoint.
 */
final class VerifyReceiptCommandTest extends LedgerTestCase
{
    /** @var list<string> */
    private array $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testTheCommandVerifiesAReceiptWithoutADatabase(): void
    {
        $path = $this->sealedReceipt();

        // La forma literal de la tarjeta: `bin/verify-receipt <paquete.json> --cafile <psc-ca.pem>`.
        $result = $this->runCommand([$path, '--cafile', TimestampFixture::caFile()]);

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('sin base de datos, sin red', $result['output']);
        self::assertStringContainsString('CA del PSC', $result['output']);
        self::assertStringContainsString('(--cafile)', $result['output']);
        self::assertStringContainsString('veredicto: verificado', $result['output']);
        self::assertStringContainsString('documento·hash', $result['output']);
        self::assertStringContainsString('sello·enlace', $result['output']);
    }

    public function testTheEqualsFormOfTheFlagsAlsoWorks(): void
    {
        $path = $this->sealedReceipt();

        $result = $this->runCommand([$path, '--cafile=' . TimestampFixture::caFile()]);

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('veredicto: verificado', $result['output']);
    }

    public function testTheCommandRejectsAReceiptWithOneChangedByte(): void
    {
        $path = $this->sealedReceipt();
        $json = (string) file_get_contents($path);
        // Un byte del documento canónico: el hash deja de salir.
        file_put_contents($path, str_replace('"origin":"web"', '"origin":"wev"', $json));

        $result = $this->runCommand([$path, '--cafile=' . TimestampFixture::caFile()]);

        self::assertSame(1, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('FALLA', $result['output']);
        self::assertStringContainsString('documento·hash', $result['output']);
        self::assertStringContainsString('veredicto: falla', $result['output']);
    }

    public function testAReceiptWithoutSealIsAMarkWithoutWitnessAndExitsZero(): void
    {
        $path = $this->receipt(sealed: false);

        $result = $this->runCommand([$path, '--cafile=' . TimestampFixture::caFile()]);

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('veredicto: marca sin constancia', $result['output']);
        self::assertStringContainsString('no hay ninguna prueba que comprometa su hash', $result['output']);
        self::assertStringNotContainsString('FALLA', $result['output'], 'no es un error genérico: es una marca sin constancia');
    }

    public function testWithoutTheCaTheReceiptIsUnverifiedAndNeverOk(): void
    {
        $path = $this->sealedReceipt();

        $result = $this->runCommand([$path]);

        self::assertSame(2, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('veredicto: sin verificar', $result['output']);
        self::assertStringContainsString('--cafile', $result['output']);
        self::assertStringNotContainsString('veredicto: verificado', $result['output']);
    }

    public function testTheJsonOutputCarriesTheVerdictTheInstantsAndTheChecks(): void
    {
        $path = $this->sealedReceipt();

        $result = $this->runCommand([$path, '--cafile=' . TimestampFixture::caFile(), '--json']);
        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);

        /** @var array<string, mixed> $report */
        $report = json_decode($result['output'], true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('openclockin/evidence/v1', $report['format']);
        self::assertSame('verificado', $report['verdict']);
        self::assertSame(0, $report['exit']);
        self::assertTrue($report['offline'], 'el comando no abre ninguna conexión');
        self::assertSame((string) TimestampFixture::expected()['punch']['uid'], $report['receipt']['punch_uid']);
        self::assertSame('2026-12-13T14:03:07.123456Z', $report['receipt']['occurred_at']);
        self::assertSame('2026-12-13T07:47:09.000000Z', $report['seal']['gen_time']);
        self::assertSame('ok', $report['seal']['openssl']);
        self::assertSame([], $report['failures']);
        self::assertNotEmpty($report['checks']);
    }

    public function testAnUnreadablePackageIsAUsageError(): void
    {
        $missing = $this->runCommand([sys_get_temp_dir() . '/no-existe-' . bin2hex(random_bytes(4)) . '.json']);
        self::assertSame(3, $missing['exit'], 'salida del comando: ' . $missing['output']);
        self::assertStringContainsString('paquete ilegible', $missing['output']);

        $path = $this->temporaryFile('{"canon": ');
        $broken = $this->runCommand([$path]);
        self::assertSame(3, $broken['exit'], 'salida del comando: ' . $broken['output']);
        self::assertStringContainsString('no es JSON', $broken['output']);

        $otherVersion = $this->temporaryFile((string) json_encode(
            ['canon' => 'openclockin/evidence/v2', 'record' => ['canonical' => '{}', 'sha256' => 'x', 'punch_uid' => 'y']],
        ));
        $rejected = $this->runCommand([$otherVersion]);
        self::assertSame(3, $rejected['exit'], 'salida del comando: ' . $rejected['output']);
        self::assertStringContainsString('formato no soportado', $rejected['output']);
    }

    public function testTheCommandDoesNotEvenLinkTheDatabaseLayer(): void
    {
        // La promesa «sin base de datos» no depende de que la base no esté: el comando no
        // tiene por dónde conectarse. Si alguien mete `Db::` aquí, esta prueba lo dice.
        $source = (string) file_get_contents(dirname(__DIR__) . '/bin/verify-receipt');

        self::assertStringNotContainsString('Db::', $source);
        self::assertStringNotContainsString('PGHOST', $source);
        self::assertStringNotContainsString('DATABASE_URL', $source);
    }

    /** Un recibo sellado con el token de la TSA local, tal como lo emite el libro. */
    private function sealedReceipt(): string
    {
        return $this->receipt(sealed: true);
    }

    private function receipt(bool $sealed): string
    {
        $expected = TimestampFixture::expected();
        $ledger = new Ledger($this->database->pdo());
        /** @var array<string, string> $punch */
        $punch = $expected['punch'];
        $ledger->appendPunch($this->fixturePunch());

        if ($sealed) {
            /** @var array<string, string> $seal */
            $seal = $expected['seal'];
            $ledger->recordSeal(new SealRecord(
                punchUid: $punch['uid'],
                tokenDer: TimestampFixture::punchToken(),
                messageImprintHex: $seal['message_imprint'],
                policyOid: $seal['policy_oid'],
                serialNumber: $seal['serial_number'],
                genTime: $this->instant($seal['gen_time']),
            ));
        }

        $bundle = $ledger->issueEvidenceBundle($punch['uid']);

        return $this->temporaryFile($bundle['canonical']);
    }

    private function temporaryFile(string $contents): string
    {
        $path = sys_get_temp_dir() . '/recibo-' . bin2hex(random_bytes(6)) . '.json';
        file_put_contents($path, $contents);
        $this->files[] = $path;

        return $path;
    }

    /**
     * El comando corre sin entorno de base de datos y con un puerto muerto: si intentara
     * conectar, reventaría en vez de verificar.
     *
     * @param list<string> $arguments
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $arguments): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/verify-receipt'], $arguments);

        $environment = [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => '127.0.0.1',
            'PGPORT' => '1',
            'OPENSSL' => getenv('OPENSSL') ?: 'openssl',
        ];

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-receipt');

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
}
