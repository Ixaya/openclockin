<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Seal\ProviderRegistry;
use OpenClockIn\Tests\Support\Command;
use OpenClockIn\Tests\Support\FakePsc;
use OpenClockIn\Tests\Support\LocalTsa;

/**
 * `bin/psc-conformance`: la prueba que habilita (o veta) un proveedor de producción.
 *
 * Se mide con el binario de verdad contra un PSC falso por HTTP, que firma con una TSA local
 * propia. Lo que se comprueba es lo que la tarjeta pide: que el token lo acepte
 * `openssl ts -verify` con la cadena de ese proveedor, que el resultado quede guardado con su
 * fecha, y que sin prueba aprobada no se pueda activar producción.
 */
final class PscConformanceCommandTest extends LedgerTestCase
{
    private ?FakePsc $psc = null;

    protected function tearDown(): void
    {
        $this->psc?->stop();
        $this->psc = null;

        parent::tearDown();
    }

    public function testAConformanceRunSealsASyntheticRecordAndRecordsTheResult(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory());
        $this->register($this->testRow('alpha', (string) $this->psc->url, (string) file_get_contents(LocalTsa::caFile())));

        $run = $this->conformance('alpha');

        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('conformidad de PSC · alpha', $run['output']);
        self::assertStringContainsString('registro         sintético sha256:', $run['output']);
        self::assertStringContainsString('openssl ts -verify -digest', $run['output']);
        self::assertStringContainsString('resultado: CONFORME', $run['output']);

        $row = (new ProviderRegistry($this->database->pdo()))->row('alpha');
        self::assertIsArray($row);
        self::assertTrue($row['conformance_ok']);
        self::assertNotNull($row['conformance_tested_at'], 'la fecha de la prueba se guarda');
        self::assertStringContainsString('openssl ts -verify acepta el token', (string) $row['conformance_detail']);

        // Lo que viaja al proveedor es una huella sintética: ni una marca, ni una persona.
        self::assertStringNotContainsString('EMP-001', $run['output']);
        self::assertStringNotContainsString('Trabajadora', $run['output']);
        self::assertSame(0, (int) $this->database->pdo()->query('SELECT count(*) FROM punch')->fetchColumn());
    }

    public function testAChainThatIsNotTheProvidersFails(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory());
        // La cadena de OTRA TSA: es lo que pasa si alguien copia el PEM equivocado.
        $this->register($this->testRow('alpha', (string) $this->psc->url, (string) file_get_contents(LocalTsa::caFile('-beta'))));

        $run = $this->conformance('alpha');

        self::assertSame(1, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('resultado: NO CONFORME', $run['output']);

        $row = (new ProviderRegistry($this->database->pdo()))->row('alpha');
        self::assertIsArray($row);
        self::assertFalse($row['conformance_ok']);
        self::assertNotNull($row['conformance_tested_at'], 'también se guarda cuando falla');
    }

    public function testAProviderWithoutAChainCannotBeConformant(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory());
        $this->register($this->testRow('alpha', (string) $this->psc->url, null));

        $run = $this->conformance('alpha');

        self::assertSame(1, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('no tiene cadena CA', $run['output']);
        self::assertSame(
            0,
            (int) $this->database->pdo()->query('SELECT count(*) FROM seal')->fetchColumn(),
            'sin cadena ni siquiera se sella: no se puede probar nada',
        );
    }

    public function testTheProductionEnvironmentIsNeverUsedForConformance(): void
    {
        $this->register([
            'code' => 'alpha-prod',
            'psc_code' => 'alpha-acreditado',
            'name' => 'PSC acreditado',
            'legal_name' => 'Prestador Acreditado, S.A. de C.V.',
            'dof_accredited_on' => '2011-12-14',
            'environment' => 'production',
            'endpoint' => 'https://tsa.acreditado.example/tst',
            'policy_oid' => '1.2.3.4.1',
            'ca_chain_pem' => (string) file_get_contents(LocalTsa::caFile()),
        ]);

        $run = $this->conformance('alpha-prod');

        self::assertSame(2, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('la conformidad se corre contra el entorno de pruebas', $run['output']);
        self::assertSame(0, (int) $this->database->pdo()->query('SELECT count(*) FROM seal')->fetchColumn());
    }

    public function testTheConformanceOfTheTestEnvironmentIsWhatEnablesProduction(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory());
        $chain = (string) file_get_contents(LocalTsa::caFile());

        $this->register($this->testRow('alpha-test', (string) $this->psc->url, $chain, '1.2.3.4.1', 'local-alpha'));
        $this->register([
            'code' => 'alpha-prod',
            'psc_code' => 'local-alpha',
            'name' => 'PSC acreditado',
            'legal_name' => 'Prestador Acreditado, S.A. de C.V.',
            'dof_accredited_on' => '2011-12-14',
            'environment' => 'production',
            'endpoint' => 'https://tsa.acreditado.example/tst',
            'policy_oid' => '1.2.3.4.1',
            'ca_chain_pem' => $chain,
        ]);

        // 1. Sin prueba: el registro y el trigger dicen que no.
        $refused = $this->sealProvider(['--activate=alpha-prod']);
        self::assertSame(2, $refused['exit'], 'salida: ' . $refused['output']);
        self::assertStringContainsString('no hay prueba de conformidad aprobada', $refused['output']);

        // 2. Se prueba el entorno de pruebas del mismo prestador.
        $tested = $this->conformance('alpha-test');
        self::assertSame(0, $tested['exit'], 'salida: ' . $tested['output']);

        // 3. Ahora sí, y queda activo.
        $activated = $this->sealProvider(['--activate=alpha-prod']);
        self::assertSame(0, $activated['exit'], 'salida: ' . $activated['output']);

        $row = (new ProviderRegistry($this->database->pdo()))->activeRow();
        self::assertIsArray($row);
        self::assertSame('alpha-prod', (string) $row['code']);
    }

    public function testTheListShowsWhoIsActiveAndWhoHasConformance(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory());
        $this->register($this->testRow('alpha', (string) $this->psc->url, (string) file_get_contents(LocalTsa::caFile())));
        $this->register($this->testRow('beta', 'http://127.0.0.1:9/tst', (string) file_get_contents(LocalTsa::caFile('-beta')), '1.2.3.4.2'));

        self::assertSame(0, $this->conformance('alpha')['exit']);
        self::assertSame(0, $this->sealProvider(['--activate=alpha'])['exit']);

        $run = $this->sealProvider(['--list']);

        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertMatchesRegularExpression('/\* alpha\s+rfc3161\s+test/', $run['output'], 'el activo se marca');
        self::assertStringContainsString('nivel          test — sello de pruebas', $run['output']);
        self::assertStringContainsString('conformidad    CONFORME el', $run['output']);
        self::assertStringContainsString('sin probar (no se puede activar en producción)', $run['output']);
    }

    public function testABasicCredentialComesFromTheSecretAndNeverFromTheDatabase(): void
    {
        $this->psc = FakePsc::start(LocalTsa::directory(), 'basic-auth', [
            'FAKE_PSC_BASIC' => 'ixaya:clave-del-vault',
        ]);

        $this->register(array_merge($this->testRow('alpha', (string) $this->psc->url, (string) file_get_contents(LocalTsa::caFile())), [
            'auth_kind' => 'basic',
            'auth_secret_ref' => 'OPENCLOCKIN_PSC_ALPHA_BASIC',
        ]));

        // 1. Sin el secreto en el entorno no se puede ni intentar, y lo dice.
        $missing = $this->conformance('alpha');
        self::assertSame(2, $missing['exit'], 'salida: ' . $missing['output']);
        self::assertStringContainsString('OPENCLOCKIN_PSC_ALPHA_BASIC', $missing['output']);
        self::assertStringNotContainsString('clave-del-vault', $missing['output'], 'el valor no aparece ni en el error');

        // 2. Con el secreto en el entorno (y sólo ahí) el proveedor contesta y firma.
        $run = $this->conformance('alpha', ['OPENCLOCKIN_PSC_ALPHA_BASIC' => 'ixaya:clave-del-vault']);
        self::assertSame(0, $run['exit'], 'salida: ' . $run['output']);
        self::assertStringContainsString('resultado: CONFORME', $run['output']);

        // 3. Y en la base sólo está el NOMBRE del secreto.
        $dump = (string) $this->database->pdo()
            ->query('SELECT code || \'|\' || auth_kind || \'|\' || auth_secret_ref FROM sealing_provider')
            ->fetchColumn();
        self::assertSame('alpha|basic|OPENCLOCKIN_PSC_ALPHA_BASIC', $dump);
        self::assertStringNotContainsString('clave-del-vault', $dump);
    }

    /**
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function conformance(string $code, array $environment = []): array
    {
        return Command::run(['bin/psc-conformance', '--provider=' . $code], $environment, $this->database->name);
    }

    /**
     * @param list<string> $arguments
     *
     * @return array{exit: int, output: string}
     */
    private function sealProvider(array $arguments): array
    {
        return Command::run(array_merge(['bin/seal-provider'], $arguments), [], $this->database->name);
    }

    /** @param array<string, mixed> $row */
    private function register(array $row): void
    {
        (new ProviderRegistry($this->database->pdo()))->register($row);
    }

    /**
     * @return array<string, mixed>
     */
    private function testRow(
        string $code,
        string $endpoint,
        ?string $chain,
        string $policy = '1.2.3.4.1',
        ?string $pscCode = null,
    ): array {
        return [
            'code' => $code,
            'psc_code' => $pscCode ?? 'local-' . $code,
            'name' => 'TSA de pruebas ' . $code,
            'legal_name' => 'Ixaya Local Test TSA ' . $code,
            'environment' => 'test',
            'endpoint' => $endpoint,
            'policy_oid' => $policy,
            'ca_chain_pem' => $chain,
        ];
    }
}
