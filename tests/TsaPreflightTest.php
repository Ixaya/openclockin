<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Tests\Support\Command;
use OpenClockIn\Tests\Support\FakeNtp;
use OpenClockIn\Tests\Support\InstanceTsa;
use OpenClockIn\Tests\Support\TsaServer;
use PHPUnit\Framework\TestCase;

/**
 * Las tres compuertas que `bin/tsa-serve` pasa **antes** de escuchar, medidas con el comando
 * de verdad y su código de salida.
 *
 * Esto es lo que separa una TSA de un firmador: se niega a arrancar si el reloj no es el
 * correcto (una TSA con el reloj mal firma el pasado), si la exposición no es segura (una
 * TSA abierta emite sellos a cualquiera) o si le faltan los ficheros con los que firmar.
 */
final class TsaPreflightTest extends TestCase
{
    private InstanceTsa $tsa;

    private FakeNtp $ntp;

    protected function setUp(): void
    {
        $this->tsa = InstanceTsa::create();
        $this->ntp = FakeNtp::start(0.0);
    }

    protected function tearDown(): void
    {
        $this->ntp->stop();
    }

    public function testWithTheClockInSyncItPassesAndDoesNotListen(): void
    {
        $result = $this->check(['--dir' => $this->tsa->directory]);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('comprobaciones pasadas', $result['output']);
        self::assertStringContainsString('sello propio de la instancia: no es una constancia NOM-151', $result['output']);
    }

    public function testAClockThatIsTenMinutesBehindStopsItWithAClearMessage(): void
    {
        $this->ntp->stop();
        $this->ntp = FakeNtp::start(600.0);

        $result = $this->check(['--dir' => $this->tsa->directory]);

        self::assertSame(3, $result['exit'], $result['output']);
        self::assertStringContainsString('no arranco', $result['output']);
        self::assertStringContainsString('atrasado 600.0 s', $result['output']);
        self::assertStringContainsString('firma el pasado', $result['output']);
    }

    public function testAClockThatIsAheadAlsoStopsIt(): void
    {
        $this->ntp->stop();
        $this->ntp = FakeNtp::start(-900.0);

        $result = $this->check(['--dir' => $this->tsa->directory]);

        self::assertSame(3, $result['exit'], $result['output']);
        self::assertStringContainsString('adelantado 900.0 s', $result['output']);
    }

    public function testWithoutAnyClockReferenceItRefusesInsteadOfInventingTheHour(): void
    {
        $result = $this->check([
            '--dir' => $this->tsa->directory,
            '--ntp' => '127.0.0.1:' . TsaServer::freePort(),
        ]);

        self::assertSame(3, $result['exit'], $result['output']);
        self::assertStringContainsString('ningún servidor NTP contestó', $result['output']);
        self::assertStringContainsString('no se puede afirmar que el reloj sea el correcto', $result['output']);
    }

    public function testAnSntpKissOfDeathIsNotAClockReference(): void
    {
        $this->ntp->stop();
        $this->ntp = FakeNtp::start(0.0, stratum: 0);

        $result = $this->check(['--dir' => $this->tsa->directory]);

        self::assertSame(3, $result['exit'], $result['output']);
        self::assertStringContainsString('ningún servidor NTP contestó', $result['output']);
    }

    public function testAllowUnsyncedOnlyWorksOutsideProductionAndSaysSoLoudly(): void
    {
        $development = $this->check([
            '--dir' => $this->tsa->directory,
            '--ntp' => '127.0.0.1:' . TsaServer::freePort(),
            '--allow-unsynced' => null,
        ]);

        self::assertSame(0, $development['exit'], $development['output']);
        self::assertStringContainsString('SIN COMPROBAR', $development['output']);

        $production = $this->check([
            '--dir' => $this->tsa->directory,
            '--allow-unsynced' => null,
            'env' => ['APP_ENV' => 'production'],
        ]);

        self::assertSame(2, $production['exit'], $production['output']);
        self::assertStringContainsString('no se admite con APP_ENV=production', $production['output']);
    }

    public function testExposingItWithoutTheInstanceSecretIsRefused(): void
    {
        $result = $this->check(['--dir' => $this->tsa->directory, '--bind' => '0.0.0.0']);

        self::assertSame(4, $result['exit'], $result['output']);
        self::assertStringContainsString('sin OPENCLOCKIN_TSA_SECRET', $result['output']);
        self::assertStringContainsString('cualquiera que llegue a esa interfaz', $result['output']);
    }

    public function testExposingItWithTheSecretIsAccepted(): void
    {
        $result = $this->check([
            '--dir' => $this->tsa->directory,
            '--bind' => '0.0.0.0',
            'env' => ['OPENCLOCKIN_TSA_SECRET' => str_repeat('s', 40)],
        ]);

        self::assertSame(0, $result['exit'], $result['output']);
        self::assertStringContainsString('credencial: sí', $result['output']);
    }

    public function testAShortSecretIsAConfigurationErrorAndNotAQuietDowngrade(): void
    {
        $result = $this->check([
            '--dir' => $this->tsa->directory,
            '--bind' => '0.0.0.0',
            'env' => ['OPENCLOCKIN_TSA_SECRET' => 'corta'],
        ]);

        self::assertSame(2, $result['exit'], $result['output']);
        self::assertStringContainsString('hacen falta al menos 32', $result['output']);
    }

    public function testABindThatIsANameIsRefused(): void
    {
        $result = $this->check(['--dir' => $this->tsa->directory, '--bind' => 'localhost']);

        self::assertSame(2, $result['exit'], $result['output']);
        self::assertStringContainsString('tiene que ser una IP literal', $result['output']);
    }

    public function testAnIncompleteTsaIsListedAndNotSignedWith(): void
    {
        $empty = sys_get_temp_dir() . '/openclockin-tsa-vacia-' . bin2hex(random_bytes(4));
        mkdir($empty, 0o700, true);

        $result = $this->check(['--dir' => $empty]);

        self::assertSame(5, $result['exit'], $result['output']);
        self::assertStringContainsString('está incompleta', $result['output']);
        self::assertStringContainsString('tsa.cnf', $result['output']);
        self::assertStringContainsString('ca.crt', $result['output']);
    }

    /**
     * @param array<string, string|null> $options opciones tal cual (`--dir` => ruta, `--allow-unsynced` => null)
     *                                            más `env` con variables de entorno extra
     *
     * @return array{exit: int, output: string}
     */
    private function check(array $options): array
    {
        $command = ['bin/tsa-serve', '--check'];
        $environment = ['OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl'];

        $hasNtp = false;
        foreach ($options as $name => $value) {
            if ($name === 'env') {
                continue;
            }

            if ($name === '--ntp') {
                $hasNtp = true;
            }

            $command[] = $value === null ? $name : $name . '=' . $value;
        }

        if (! $hasNtp) {
            $command[] = '--ntp=' . $this->ntp->server;
        }

        /** @var array<string, string> $extra */
        $extra = $options['env'] ?? [];
        foreach ($extra as $name => $value) {
            $environment[$name] = $value;
        }

        return Command::run($command, $environment);
    }
}
