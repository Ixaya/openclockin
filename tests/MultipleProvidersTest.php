<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Ledger;
use OpenClockIn\Seal\ProviderRegistry;
use OpenClockIn\Tests\Support\Command;
use OpenClockIn\Tests\Support\FakePsc;
use OpenClockIn\Tests\Support\LocalTsa;
use PDO;

/**
 * Criterio de aceptación del registro de proveedores, medido con el proceso de verdad:
 *
 *   · el **mismo binario** sella con dos proveedores distintos cambiando sólo la fila activa
 *     de la base (no hay reinicio de configuración, no hay otra imagen);
 *   · cada sello guarda **su** cadena, así que las seis marcas verifican con
 *     `bin/verify-chain` sin ninguna CA en el entorno y sin que importe quién esté activo;
 *   · un token de un proveedor **no** verifica con la cadena del otro (si no, la prueba
 *     anterior no demostraría nada).
 */
final class MultipleProvidersTest extends LedgerTestCase
{
    private FakePsc $alpha;

    private FakePsc $beta;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alpha = FakePsc::start(LocalTsa::directory('', '1.2.3.4.1'));
        $this->beta = FakePsc::start(LocalTsa::directory('-beta', '1.2.3.4.2'));
    }

    protected function tearDown(): void
    {
        $this->alpha->stop();
        $this->beta->stop();

        parent::tearDown();
    }

    public function testTheSameBinarySealsWithTwoProvidersAndTheSixMarksStillVerify(): void
    {
        $registry = new ProviderRegistry($this->database->pdo());
        $registry->register($this->providerRow('alpha', $this->alpha->url, '1.2.3.4.1', ''));
        $registry->register($this->providerRow('beta', $this->beta->url, '1.2.3.4.2', '-beta'));

        // Tres marcas con el proveedor A.
        $registry->activate('alpha');
        $this->marks('14:0', 3);

        $first = $this->runWorker();
        self::assertSame(0, $first['exit'], 'salida: ' . $first['output']);
        self::assertStringContainsString('selladas 3', $first['output']);

        // Cambia el proveedor. Sólo cambia una fila: ni el binario ni las variables de
        // entorno del PSC se tocan (de hecho el entorno apunta a un puerto cerrado).
        $registry->activate('beta');
        $this->marks('15:0', 3);

        $second = $this->runWorker();
        self::assertSame(0, $second['exit'], 'salida: ' . $second['output']);
        self::assertStringContainsString('selladas 3', $second['output']);

        // Cada sello lleva el proveedor que lo emitió y su cadena, no la del que está activo.
        $seals = $this->database->pdo()->query(
            'SELECT provider_code, count(*) AS total,
                    encode(ca_chain_sha256, \'hex\') AS chain_sha, policy_oid
               FROM seal GROUP BY provider_code, ca_chain_sha256, policy_oid ORDER BY provider_code'
        )->fetchAll(PDO::FETCH_ASSOC);

        self::assertCount(2, $seals, 'los sellos son de dos proveedores distintos');
        self::assertSame('alpha', $seals[0]['provider_code']);
        self::assertSame(3, (int) $seals[0]['total']);
        self::assertSame('1.2.3.4.1', $seals[0]['policy_oid']);
        self::assertSame('beta', $seals[1]['provider_code']);
        self::assertSame(3, (int) $seals[1]['total']);
        self::assertSame('1.2.3.4.2', $seals[1]['policy_oid']);
        self::assertNotSame(
            $seals[0]['chain_sha'],
            $seals[1]['chain_sha'],
            'las dos cadenas son distintas: si no, verificar con una u otra no probaría nada',
        );

        // Y ahora lo que importa: las seis verifican SIN CA en el entorno. La cadena sale del
        // propio sello, que es lo que permite cambiar de PSC sin romper la evidencia anterior.
        $verified = Command::run(['bin/verify-chain'], [
            'OPENCLOCKIN_TSA_CAFILE' => '',
        ], $this->database->name);

        self::assertSame(0, $verified['exit'], 'salida: ' . $verified['output']);
        self::assertStringContainsString('6 marcas', $verified['output']);
        self::assertStringContainsString('6 sellos', $verified['output']);
        self::assertStringContainsString('0 fallos', $verified['output']);
        self::assertSame(6, substr_count($verified['output'], 'openssl ts -verify -digest: ok'), 'los seis los acepta openssl');
        self::assertSame(3, preg_match_all('/^.*sello \(proveedor\)\s+—\s+alpha$/m', $verified['output'], $matches), 'tres sellos de alpha');
        self::assertSame(3, preg_match_all('/^.*sello \(proveedor\)\s+—\s+beta$/m', $verified['output'], $matches), 'tres sellos de beta');
    }

    public function testATokenFromOneProviderDoesNotVerifyWithTheOtherChain(): void
    {
        $registry = new ProviderRegistry($this->database->pdo());
        $registry->register($this->providerRow('alpha', $this->alpha->url, '1.2.3.4.1', ''));
        $registry->activate('alpha');
        $this->marks('16:0', 1);
        self::assertSame(0, $this->runWorker()['exit']);

        // Se le pega al sello la cadena del OTRO proveedor, como haría un cambio de PSC que se
        // llevara por delante la cadena vieja. La firma deja de validar y verify-chain lo dice.
        // El libro es append-only, así que el ataque hay que hacerlo como lo haría alguien con
        // privilegios: con el trigger desactivado. Aun así se ve.
        $betaChain = (string) file_get_contents(LocalTsa::caFile('-beta'));
        $this->withTriggersDisabled('seal', ['seal_append_only'], function () use ($betaChain): void {
            $update = $this->database->pdo()->prepare(
                'UPDATE seal SET ca_chain_pem = :pem, ca_chain_sha256 = decode(:sha, \'hex\')'
            );
            $update->execute([':pem' => $betaChain, ':sha' => hash('sha256', $betaChain)]);
        });

        $verified = Command::run(['bin/verify-chain'], ['OPENCLOCKIN_TSA_CAFILE' => ''], $this->database->name);

        self::assertSame(1, $verified['exit'], 'con la cadena equivocada no puede salir bien');
        self::assertStringContainsString('sello·enlace', $verified['output']);
        self::assertStringContainsString('failed', $verified['output']);
    }

    public function testTheWorkerDoesNotFallBackToTheEnvironmentWhenTheRegistryIsActive(): void
    {
        // El entorno apunta a un PSC caído. Si el worker lo usara, la marca quedaría en cola.
        $registry = new ProviderRegistry($this->database->pdo());
        $registry->register($this->providerRow('alpha', $this->alpha->url, '1.2.3.4.1', ''));
        $registry->activate('alpha');
        $this->marks('17:0', 2);

        $run = $this->runWorker();

        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('selladas 2', $run['output']);
        self::assertSame(
            2,
            (int) $this->database->pdo()->query('SELECT count(*) FROM seal')->fetchColumn(),
            'selló con el proveedor del registro, no con el entorno',
        );
    }

    public function testTheHealthEndpointReportsTheActiveProviderTheQueueAndTheLastSeal(): void
    {
        $registry = new ProviderRegistry($this->database->pdo());
        $registry->register($this->providerRow('alpha', $this->alpha->url, '1.2.3.4.1', ''));
        $registry->activate('alpha');
        $this->marks('18:0', 2);

        $app = new \OpenClockIn\Http\App($this->database->pdo());
        $before = json_decode($app->handle(new \OpenClockIn\Http\Request('GET', '/salud'))->body, true);

        self::assertIsArray($before);
        self::assertSame('registry', $before['sellado']['source']);
        self::assertSame('alpha', $before['sellado']['provider']['code']);
        self::assertSame(2, $before['sellado']['queue']['pending'], 'las dos marcas están en cola');
        self::assertNull($before['sellado']['queue']['last_sealed_at']);

        self::assertSame(0, $this->runWorker()['exit']);

        $after = json_decode($app->handle(new \OpenClockIn\Http\Request('GET', '/salud'))->body, true);
        self::assertIsArray($after);
        self::assertSame(0, $after['sellado']['queue']['pending']);
        self::assertNotNull($after['sellado']['queue']['last_sealed_at'], 'cuándo fue el último sello bueno');
    }

    /**
     * @return array<string, mixed>
     */
    private function providerRow(string $code, string $endpoint, string $policy, string $tsaSuffix): array
    {
        return [
            'code' => $code,
            'psc_code' => 'local-' . $code,
            'name' => 'TSA de pruebas ' . $code,
            'legal_name' => 'Ixaya Local Test TSA ' . $code,
            'environment' => 'test',
            'endpoint' => $endpoint,
            'policy_oid' => $policy,
            'ca_chain_pem' => (string) file_get_contents(LocalTsa::caFile($tsaSuffix)),
        ];
    }

    private function marks(string $minuteBase, int $howMany): void
    {
        $ledger = new Ledger($this->database->pdo());
        [$hours, $minutes] = array_map('intval', explode(':', $minuteBase));

        for ($index = 0; $index < $howMany; $index++) {
            $ledger->appendPunch($this->punch(
                $this->newUid(),
                sprintf('2026-12-13T%02d:%02d:%02d.000000Z', $hours, $minutes + $index, $index),
                $index % 2 === 0 ? 'in' : 'out',
            ));
        }
    }

    /** @return array{exit: int, output: string} */
    private function runWorker(): array
    {
        // Sin transporte, sin URL y sin CA en el entorno: si el worker sellara con esto, no
        // habría a quién preguntarle. Lo único que sabe es la base.
        return Command::run(['bin/seal-worker'], [
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => 'http://127.0.0.1:' . FakePsc::freePort() . '/tst',
            'OPENCLOCKIN_PSC_TIMEOUT' => '2',
            'OPENCLOCKIN_TSA_CAFILE' => '',
        ], $this->database->name);
    }
}
