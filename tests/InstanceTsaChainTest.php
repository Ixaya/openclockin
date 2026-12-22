<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\EvidenceReceipt;
use OpenClockIn\Ledger;
use OpenClockIn\OpensslTimestamp;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\Seal\SealClient;
use OpenClockIn\Tests\Support\FakeNtp;
use OpenClockIn\Tests\Support\InstanceTsa;
use OpenClockIn\Tests\Support\TsaServer;
use RuntimeException;

/**
 * El camino completo con la TSA propia: marca en el libro, token emitido por HTTP por
 * `bin/tsa-serve`, sello guardado con su nivel, `bin/verify-chain` en verde con la CA de la
 * instancia y un recibo que dice lo que es y lo que **no** es.
 *
 * Es la prueba que pedía la tarjeta: usar la TSA local en vez de fixtures. Nada de esto
 * toca un PSC, así que también es la prueba de que el producto se puede ejercitar entero
 * sin contratar a nadie.
 */
final class InstanceTsaChainTest extends LedgerTestCase
{
    private InstanceTsa $tsa;

    private FakeNtp $ntp;

    private TsaServer $server;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tsa = InstanceTsa::create();
        $this->ntp = FakeNtp::start(0.0);
        $this->server = TsaServer::start($this->tsa, $this->ntp->server);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        $this->ntp->stop();
        parent::tearDown();
    }

    public function testTheChainVerifiesWithTheInstanceCaAndSaysTheSealIsOurOwn(): void
    {
        $punchUid = $this->sealAPunch();

        $result = $this->verifyChain();

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('0 fallos', $result['output']);
        self::assertStringContainsString('sello (nivel)', $result['output']);
        self::assertStringContainsString('sello propio (self_signed)', $result['output']);
        self::assertStringContainsString('sello propio de la instancia: no es una constancia NOM-151', $result['output']);
        self::assertStringContainsString($punchUid, $result['output']);
    }

    public function testTheReceiptDeclaresSelfSignedAndCarriesTheNegativeNote(): void
    {
        $punchUid = $this->sealAPunch();

        $stored = (new Ledger($this->database->pdo()))->issueEvidenceBundle($punchUid);
        $bundle = json_decode((string) $stored['canonical'], true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($bundle);

        $report = (new ChainVerifier(
            $this->database->pdo(),
            new PunchCanonicalizer(),
            new OpensslTimestamp(caFile: $this->tsa->caFile),
        ))->verifyDocument($bundle);

        self::assertSame([], array_values(array_filter(
            $report['checks'],
            static fn (array $check): bool => $check['ok'] !== true,
        )), 'el recibo tiene que verificar sin fallos');
        self::assertSame('self_signed', $report['seal']['level']);
        self::assertSame('sello propio de la instancia: no es una constancia NOM-151', $report['seal']['level_note']);
        self::assertSame('verificado', EvidenceReceipt::verdictOf($report));

        // Y el paquete lo lleva escrito, no sólo el informe: un recibo se lee años después.
        self::assertSame(
            'sello propio de la instancia: no es una constancia NOM-151',
            $bundle['seal']['level_note'] ?? null,
        );
        self::assertStringContainsString('no es una constancia NOM-151', (string) ($bundle['seal']['statement'] ?? '') . ($bundle['seal']['level_note'] ?? ''));
    }

    public function testTheReceiptCommandVerifiesWithTheInstanceCaAndPrintsWhatItIsNot(): void
    {
        $punchUid = $this->sealAPunch();
        $stored = (new Ledger($this->database->pdo()))->issueEvidenceBundle($punchUid);

        $path = tempnam(sys_get_temp_dir(), 'oc-recibo-');
        if ($path === false) {
            throw new RuntimeException('no se pudo crear el recibo temporal');
        }
        file_put_contents($path, (string) $stored['canonical']);

        try {
            $result = $this->runCommand(
                [dirname(__DIR__) . '/bin/verify-receipt', $path, '--cafile', $this->tsa->caFile],
                ['OPENCLOCKIN_TSA_CAFILE' => ''],
            );
        } finally {
            @unlink($path);
        }

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('verificado', $result['output']);
        self::assertStringContainsString('self_signed', $result['output']);
        self::assertStringContainsString('sello propio de la instancia: no es una constancia NOM-151', $result['output']);
    }

    private function sealAPunch(): string
    {
        $punchUid = $this->newUid();
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($punchUid));

        $row = $ledger->punchRow($punchUid);
        self::assertNotNull($row);

        $previous = [];
        foreach ([
            'APP_ENV' => 'development',
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => $this->server->url(),
            'OPENCLOCKIN_PSC_POLICY_OID' => $this->tsa->policy,
            'OPENCLOCKIN_TSA_CAFILE' => $this->tsa->caFile,
            'OPENCLOCKIN_TSA_INSTANCE' => '1',
        ] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            $outcome = SealClient::fromEnvironment()->seal($punchUid, (string) $row['record_hash']);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        self::assertSame('sealed', $outcome->kind, 'no se pudo sellar: ' . $outcome->detail);
        self::assertNotNull($outcome->seal);
        $ledger->recordSeal($outcome->seal);

        return $punchUid;
    }

    /** @return array{exit: int, output: string} */
    private function verifyChain(): array
    {
        return $this->runCommand(
            [dirname(__DIR__) . '/bin/verify-chain'],
            ['OPENCLOCKIN_TSA_CAFILE' => $this->tsa->caFile],
        );
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $overrides variables de entorno (cadena vacía = quitarla)
     *
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $command, array $overrides = []): array
    {
        $environment = array_merge(array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], static fn (string $value): bool => $value !== ''), array_filter(
            $overrides,
            static fn (string $value): bool => $value !== '',
        ));

        $process = proc_open(
            array_merge([PHP_BINARY], $command),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $environment,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('no se pudo lanzar ' . $command[0]);
        }

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }
}
