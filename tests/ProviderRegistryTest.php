<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Seal\ProviderRefused;
use OpenClockIn\Seal\ProviderRegistry;
use OpenClockIn\Seal\SealClient;
use OpenClockIn\Seal\TransportRefused;
use OpenClockIn\Tests\Support\LocalTsa;
use PDO;
use PDOException;

/**
 * El registro de proveedores: que sea una lista y no texto libre, que no guarde credenciales
 * y que producción no se active sin prueba de conformidad.
 */
final class ProviderRegistryTest extends LedgerTestCase
{
    public function testTwoProvidersAreRegisteredAndOnlyOneIsEverActive(): void
    {
        $registry = $this->registry();
        $pdo = $this->database->pdo();

        self::assertSame('alpha', $registry->register($this->provider('alpha', '1.2.3.4.1')));
        self::assertSame('beta', $registry->register($this->provider('beta', '1.2.3.4.2')));
        self::assertSame(['alpha', 'beta'], array_column($registry->all(), 'code'));
        self::assertNull($registry->activeRow(), 'registrar no activa: activar es otra decisión');

        $registry->activate('alpha');
        self::assertSame('alpha', (string) $registry->activeRow()['code']);

        $registry->activate('beta');
        self::assertSame('beta', (string) $registry->activeRow()['code'], 'el último elegido manda');
        self::assertSame(
            1,
            (int) $pdo->query('SELECT count(*) FROM sealing_provider WHERE active')->fetchColumn(),
            'una instancia tiene un proveedor, no dos',
        );
    }

    public function testTheDatabaseItselfRefusesTwoActiveProviders(): void
    {
        $registry = $this->registry();
        $registry->register($this->provider('alpha'));
        $registry->register($this->provider('beta'));
        $registry->activate('alpha');

        // El índice parcial `sealing_provider_one_active` es el cinturón: aunque alguien
        // escriba por SQL, no caben dos.
        $this->expectException(PDOException::class);
        $this->database->pdo()->exec('UPDATE sealing_provider SET active = true WHERE code = \'beta\'');
    }

    public function testACredentialCannotBeStoredOnlyItsSecretName(): void
    {
        $registry = $this->registry();

        try {
            $registry->register(array_merge($this->provider('alpha'), [
                'auth_kind' => 'basic',
                'auth_secret_ref' => 'usuario:clave-de-verdad',
            ]));
            self::fail('un valor pegado en auth_secret_ref tiene que rechazarse');
        } catch (ProviderRefused $e) {
            self::assertStringContainsString('NOMBRE del secreto', $e->getMessage());
        }

        $registry->register(array_merge($this->provider('alpha'), [
            'auth_kind' => 'basic',
            'auth_secret_ref' => 'OPENCLOCKIN_PSC_ALPHA_BASIC',
        ]));

        $row = $registry->row('alpha');
        self::assertIsArray($row);
        self::assertSame('basic', (string) $row['auth_kind']);
        self::assertSame('OPENCLOCKIN_PSC_ALPHA_BASIC', (string) $row['auth_secret_ref']);

        // Y lo que hay en la base es el nombre, no la credencial: se lee la tabla entera y se
        // comprueba que no aparece ningún valor con la forma de un usuario:clave.
        $dump = $this->database->pdo()
            ->query('SELECT code || \'|\' || coalesce(auth_secret_ref, \'\') FROM sealing_provider')
            ->fetchAll(PDO::FETCH_COLUMN);
        self::assertSame(['alpha|OPENCLOCKIN_PSC_ALPHA_BASIC'], $dump);
    }

    public function testARegistryRowCannotBeAnUnannouncedUrl(): void
    {
        $registry = $this->registry();

        try {
            // Sin nombre, sin razón social y sin cadena: es lo que se quiere impedir.
            $registry->register(['code' => 'suelto', 'endpoint' => 'https://psc.example/tst']);
            self::fail('una URL suelta no se puede registrar');
        } catch (ProviderRefused $e) {
            self::assertStringContainsString('name', $e->getMessage());
        }

        try {
            $registry->register(array_merge($this->provider('suelto'), ['endpoint' => '/var/lib/tsa']));
            self::fail('un endpoint que no es URL tiene que rechazarse');
        } catch (ProviderRefused $e) {
            self::assertStringContainsString('URL', $e->getMessage());
        }
    }

    public function testProductionIsNotActivatedWithoutAConformanceTest(): void
    {
        $registry = $this->registry();
        $registry->register($this->provider('alpha-prod', '1.2.3.4.1', [
            'environment' => 'production',
            'psc_code' => 'alpha-acreditado',
            'dof_accredited_on' => '2011-12-14',
            'endpoint' => 'https://tsa.acreditado.example/tst',
        ]));

        try {
            $registry->activate('alpha-prod');
            self::fail('sin conformidad, producción no se activa');
        } catch (ProviderRefused $e) {
            self::assertStringContainsString('prueba de conformidad', $e->getMessage());
        }

        // Y tampoco por SQL: el trigger lo impide aunque el administrador se salte el comando.
        try {
            $this->database->pdo()->exec('UPDATE sealing_provider SET active = true WHERE code = \'alpha-prod\'');
            self::fail('el trigger tiene que rechazar la activación por SQL');
        } catch (PDOException $e) {
            self::assertSame('P0001', $e->getCode());
            self::assertStringContainsString('sin prueba de conformidad', $e->getMessage());
        }

        // La conformidad se corre contra el entorno de pruebas del mismo prestador, y es la
        // que habilita su producción: contra producción nunca se sella un registro sintético.
        $registry->register($this->provider('alpha-test', '1.2.3.4.1', ['psc_code' => 'alpha-acreditado']));
        $registry->recordConformance('alpha-test', true, 'openssl ts -verify acepta el token');

        $registry->activate('alpha-prod');
        self::assertSame('alpha-prod', (string) $registry->activeRow()['code']);
    }

    public function testConformanceOfAnotherProviderDoesNotEnableProduction(): void
    {
        $registry = $this->registry();
        $registry->register($this->provider('beta-test', '1.2.3.4.2', ['psc_code' => 'beta-acreditado']));
        $registry->recordConformance('beta-test', true, 'conforme');
        $registry->register($this->provider('alpha-prod', '1.2.3.4.1', [
            'environment' => 'production',
            'psc_code' => 'alpha-acreditado',
            'dof_accredited_on' => '2011-12-14',
            'endpoint' => 'https://tsa.acreditado.example/tst',
        ]));

        $this->expectException(ProviderRefused::class);
        $registry->activate('alpha-prod');
    }

    public function testAFailedConformanceIsAlsoRecordedAndDoesNotEnable(): void
    {
        $registry = $this->registry();
        $registry->register($this->provider('alpha-test', '1.2.3.4.1', ['psc_code' => 'alpha-acreditado']));
        $registry->recordConformance('alpha-test', false, 'openssl ts -verify NO acepta el token');

        $row = $registry->row('alpha-test');
        self::assertIsArray($row);
        self::assertFalse($row['conformance_ok']);
        self::assertSame('openssl ts -verify NO acepta el token', (string) $row['conformance_detail']);
        self::assertNotNull($row['conformance_tested_at'], 'la fecha se guarda con el resultado');
        self::assertFalse($registry->hasConformance('alpha-acreditado'));
    }

    public function testTheProviderCarriesItsOwnCodePolicyAndChain(): void
    {
        $registry = $this->registry();
        $chain = (string) file_get_contents(LocalTsa::caFile());
        $registry->register($this->provider('alpha', '1.2.3.4.1', ['ca_chain_pem' => $chain]));
        $registry->activate('alpha');

        $provider = $registry->active();
        self::assertInstanceOf(SealClient::class, $provider);
        self::assertSame('alpha', $provider->code());
        self::assertSame('1.2.3.4.1', $provider->policyOid());
        self::assertSame(trim($chain), $provider->caChainPem(), 'la cadena del proveedor viaja al sello');
    }

    public function testATestProviderCannotSealInProduction(): void
    {
        $registry = $this->registry();
        $registry->register($this->provider('alpha'));
        $registry->activate('alpha');

        $production = new ProviderRegistry($this->database->pdo(), 'production');
        self::assertTrue($production->isProduction());

        $row = $production->row('alpha');
        self::assertIsArray($row);

        $this->expectException(TransportRefused::class);
        $production->provider($row);
    }

    public function testWithoutRegistryTheInstallationKeepsUsingTheEnvironment(): void
    {
        $registry = $this->registry();

        self::assertSame([], $registry->all());
        self::assertNull($registry->activeOrNull(), 'sin registro activo se sigue con OPENCLOCKIN_PSC_URL');
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private function provider(string $code, string $policy = '1.2.3.4.1', array $extra = []): array
    {
        return array_merge([
            'code' => $code,
            'psc_code' => $code,
            'name' => 'TSA de pruebas ' . $code,
            'legal_name' => 'Ixaya Local Test TSA ' . $code,
            'environment' => 'test',
            'endpoint' => 'http://127.0.0.1:9/tst',
            'policy_oid' => $policy,
            'ca_chain_pem' => (string) file_get_contents(LocalTsa::caFile()),
        ], $extra);
    }

    private function registry(): ProviderRegistry
    {
        return new ProviderRegistry($this->database->pdo());
    }
}
