<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Tests\Support\OtsFixture;
use PHPUnit\Framework\TestCase;

/**
 * `bin/verify-anchor`: la verificación offline de una prueba de anclaje, desde la línea de
 * órdenes.
 *
 * Se lanza de verdad, con un entorno sin base de datos, y se comprueban los cuatro desenlaces:
 * verificado, pendiente, sin verificar y falla. Es la garantía que pide la tarjeta: una prueba de
 * anclaje se verifica sin red y sin base, igual que el recibo.
 */
final class VerifyAnchorCommandTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir() . '/oc-anchor-' . bin2hex(random_bytes(6));
        @mkdir($this->directory, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    public function testAPendingProofIsVerifiedAsPendingAndSaysWhatItDoesNotProve(): void
    {
        $proof = $this->write('real.ots', (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true));

        $run = $this->runCommand([$proof, '--digest=' . OtsFixture::REAL_DIGEST]);

        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('PENDIENTE', $run['output']);
        self::assertStringContainsString('no es una constancia NOM-151', $run['output']);
        self::assertStringContainsString('acredita que se pidió, no un instante', $run['output']);
    }

    public function testAConfirmedProofWithItsHeaderVerifies(): void
    {
        $digest = hash('sha256', 'documento de prueba', true);
        $fixture = OtsFixture::confirmed($digest);

        $proof = $this->write('confirmed.ots', $fixture['proof']);
        $headers = $this->write('headers.json', (string) json_encode([$fixture['height'] => $fixture['header']]));

        $run = $this->runCommand([$proof, '--digest=' . bin2hex($digest), '--headers=' . $headers]);

        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('VERIFICADO', $run['output']);
        self::assertStringContainsString('2025-12-17T19:33:20Z', $run['output']);
    }

    public function testWithoutTheHeaderTheCommandExitsTwoAndClaimsNothing(): void
    {
        $digest = hash('sha256', 'documento de prueba', true);
        $fixture = OtsFixture::confirmed($digest);
        $proof = $this->write('confirmed.ots', $fixture['proof']);

        $run = $this->runCommand([$proof, '--digest=' . bin2hex($digest)]);

        self::assertSame(2, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('SIN VERIFICAR', $run['output']);
    }

    public function testAProofThatAnchorsAnotherDigestFails(): void
    {
        $proof = $this->write('real.ots', (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true));

        $run = $this->runCommand([$proof, '--digest=' . str_repeat('ab', 32)]);

        self::assertSame(1, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('FALLA', $run['output']);
    }

    public function testAnUnreadableFileIsAUsageErrorAndNotAVerdict(): void
    {
        $proof = $this->write('basura.ots', 'esto no es una prueba');

        $run = $this->runCommand([$proof, '--digest=' . OtsFixture::REAL_DIGEST]);

        self::assertSame(3, $run['exit'], 'salida: ' . $run['output']);
    }

    public function testTheJsonOutputCarriesTheStateTheInstantsAndTheChecks(): void
    {
        $digest = hash('sha256', 'documento de prueba', true);
        $fixture = OtsFixture::confirmed($digest);
        $proof = $this->write('confirmed.ots', $fixture['proof']);
        $headers = $this->write('headers.json', (string) json_encode([$fixture['height'] => $fixture['header']]));

        $run = $this->runCommand([$proof, '--digest=' . bin2hex($digest), '--headers=' . $headers, '--json']);

        self::assertSame(0, $run['exit']);
        /** @var array<string, mixed> $report */
        $report = json_decode($run['output'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('confirmed', $report['state']);
        self::assertSame('opentimestamps', $report['kind']);
        self::assertSame('2025-12-17T19:33:20Z', $report['attested_at']);
        self::assertNotEmpty($report['checks']);
    }

    /**
     * La prueba de que la verificación es offline: el comando no importa la base de datos. Si
     * alguien lo conectara a `Db`, esto lo delata.
     */
    public function testTheCommandNeverTouchesTheDatabase(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__) . '/bin/verify-anchor');

        self::assertStringNotContainsString('Db::', $source);
        self::assertStringNotContainsString('PDO', $source);
        self::assertStringNotContainsString('CalendarClient', $source);
    }

    private function write(string $name, string $contents): string
    {
        $path = $this->directory . '/' . $name;
        file_put_contents($path, $contents);

        return $path;
    }

    /** @param list<string> $arguments */
    private function runCommand(array $arguments): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/verify-anchor'], $arguments);

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // Sin DATABASE_URL a propósito: si el comando la necesitara, fallaría.
        $environment = ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'];

        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-anchor');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'output' => (string) $output];
    }
}
