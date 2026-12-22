<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Anchor\AnchorProof;
use OpenClockIn\Anchor\AnchorStore;
use OpenClockIn\Anchor\TransparencyLogProvider;
use OpenClockIn\ChainVerifier;
use OpenClockIn\EvidenceReceipt;
use OpenClockIn\Ledger;
use OpenClockIn\Seal\SealOutcome;

/**
 * El segundo tipo de anclaje, medido por HTTP real contra un registro de transparencia.
 *
 * Lo que se demuestra: la prueba de inclusión se pide de verdad, se guarda, se verifica **sin red**
 * recalculando la raíz y un byte cambiado la tumba. El servidor es el de pruebas
 * (`tests/Support/fake-transparency-log.php`), que habla el mismo contrato que un registro de
 * verdad; lo que cambia entre uno y otro es la URL.
 */
final class TransparencyLogTest extends LedgerTestCase
{
    /** @var resource|null */
    private $server = null;

    private ?int $port = null;

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/oc-log-' . bin2hex(random_bytes(6));
        @mkdir($this->directory, 0775, true);

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $this->port = (int) substr((string) $address, strrpos((string) $address, ':') + 1);

        $command = [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, __DIR__ . '/Support/fake-transparency-log.php'];
        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $environment = ['FAKE_LOG_DIR' => $this->directory, 'PATH' => getenv('PATH') ?: '/usr/bin:/bin'];

        $this->server = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($this->server);

        $this->waitForLog();
    }

    protected function tearDown(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }

        foreach (glob($this->directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->directory);

        parent::tearDown();
    }

    public function testTheLogAnchorsTheDigestAndTheProofVerifiesOffline(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($uid));

        $digest = $this->digestOf($uid);
        $provider = new TransparencyLogProvider('log-demo', $this->url());

        $outcome = $provider->seal($uid, $digest);
        self::assertTrue($outcome->isAnchored(), 'tiene que salir una prueba de anclaje: ' . $outcome->detail);

        /** @var AnchorProof $proof */
        $proof = $outcome->anchor;
        self::assertSame('public_anchor', $proof->level);
        self::assertSame('transparency_log', $proof->kind);
        self::assertTrue($proof->isConfirmed(), 'una prueba de inclusión nace completa');

        (new AnchorStore($pdo))->record($uid, $proof);

        $document = json_decode($this->receiptJson($uid), true, 512, JSON_THROW_ON_ERROR);
        $report = (new ChainVerifier(null))->verifyDocument($document);

        self::assertSame('confirmed', $report['anchors'][0]['state']);
        self::assertSame('public_anchor', $report['anchors'][0]['level']);
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report));
    }

    public function testAProofOfAnotherLeafOrATamperedRootDoesNotVerify(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($uid));

        $provider = new TransparencyLogProvider('log-demo', $this->url());
        $outcome = $provider->seal($uid, $this->digestOf($uid));
        self::assertInstanceOf(SealOutcome::class, $outcome);
        self::assertTrue($outcome->isAnchored());

        /** @var array<string, mixed> $proof */
        $proof = json_decode((string) $outcome->anchor?->proofBytes, true, 512, JSON_THROW_ON_ERROR);
        $proof['root'] = str_repeat('ab', 32);

        $document = [
            'anchors' => [[
                'attested_at' => $proof['signed_at'],
                'digest' => $proof['leaf'],
                'headers' => (object) [],
                'kind' => 'transparency_log',
                'level' => 'public_anchor',
                'proof' => base64_encode((string) json_encode($proof)),
                'proof_sha256' => hash('sha256', (string) json_encode($proof)),
                'provider_code' => 'log-demo',
                'state' => 'confirmed',
                'statement' => 'anclaje público',
                'uid' => $this->newUid(),
            ]],
            'attests' => EvidenceReceipt::ATTESTED,
            'canon' => EvidenceReceipt::FORMAT,
            'corrections' => [],
            'record' => [
                'canonical' => $this->canonicalOf($uid),
                'kind' => 'in',
                'occurred_at' => '2026-12-13T14:03:07.123456Z',
                'origin' => 'web',
                'punch_uid' => $uid,
                'sha256' => $this->digestOf($uid),
                'shift_date' => '2026-12-13',
                'site_code' => 'MTY-01',
                'worker_code' => 'EMP-001',
            ],
            'seal' => null,
            'seal_refreshes' => [],
        ];

        $report = (new ChainVerifier(null))->verifyDocument($document);

        self::assertSame(EvidenceReceipt::FAILED, EvidenceReceipt::verdictOf($report));
    }

    public function testTheLogBuildsATreeThatKeepsWorkingWhenNewLeavesArrive(): void
    {
        $pdo = $this->database->pdo();
        $provider = new TransparencyLogProvider('log-demo', $this->url());

        $proofs = [];
        for ($i = 0; $i < 5; $i++) {
            $uid = $this->newUid();
            (new Ledger($pdo))->appendPunch($this->punch($uid, sprintf('2026-12-13T1%d:00:00.000000Z', $i)));
            $outcome = $provider->seal($uid, $this->digestOf($uid));
            self::assertTrue($outcome->isAnchored(), 'anclaje ' . $i . ': ' . $outcome->detail);
            $proofs[] = (string) $outcome->anchor?->proofBytes;
        }

        foreach ($proofs as $proofBytes) {
            /** @var array<string, mixed> $proof */
            $proof = json_decode($proofBytes, true, 512, JSON_THROW_ON_ERROR);
            self::assertTrue(
                \OpenClockIn\Anchor\MerkleProof::verify((string) hex2bin((string) $proof['leaf']), $proof['path'], (string) $proof['root']),
                'cada prueba sigue cuadrando con la raíz de su momento',
            );
        }
    }

    private function url(): string
    {
        return 'http://127.0.0.1:' . $this->port;
    }

    private function waitForLog(): void
    {
        for ($i = 0; $i < 100; $i++) {
            $handle = @fsockopen('127.0.0.1', (int) $this->port, $code, $message, 0.1);
            if (is_resource($handle)) {
                fclose($handle);

                return;
            }
            usleep(50_000);
        }

        self::fail('el registro de pruebas no arrancó');
    }

    private function digestOf(string $punchUid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT encode(record_hash, \'hex\') FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }

    private function canonicalOf(string $punchUid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT canonical FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }

    private function receiptJson(string $punchUid): string
    {
        (new Ledger($this->database->pdo()))->issueEvidenceBundle($punchUid);

        $statement = $this->database->pdo()->prepare(
            'SELECT canonical FROM evidence_bundle WHERE punch_uid = :uid ORDER BY generated_at DESC LIMIT 1'
        );
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }
}
