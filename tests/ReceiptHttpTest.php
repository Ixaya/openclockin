<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\EvidenceReceipt;
use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Ledger;
use OpenClockIn\OpensslTimestamp;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\SealRecord;
use OpenClockIn\Session;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * El recibo por HTTP: `GET /recibos/<punch_uid>`.
 *
 * Lo que se comprueba aquí no es «devuelve 200»: es que lo descargado se verifica **fuera**
 * (se le pasa `bin/verify-receipt` en pruebas, aquí la misma verificación sin base), que el
 * fichero es byte a byte el paquete registrado en `evidence_bundle`, y que el alcance es el
 * de las marcas: un trabajador no descarga el recibo de otra persona.
 */
final class ReceiptHttpTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);
        $this->database->pdo()->exec("INSERT INTO worker (code, full_name) VALUES ('EMP-002', 'Trabajador de Prueba')");
    }

    public function testTheReceiptNeedsASession(): void
    {
        $uid = $this->sealedPunch();

        $response = $this->app()->handle(new Request('GET', '/recibos/' . $uid));

        self::assertSame(303, $response->status);
        self::assertSame('/entrar?motivo=sesion', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM evidence_bundle'), 'sin sesión no se emite ni se registra nada');
    }

    public function testAWorkerDownloadsTheirOwnReceiptAndItVerifiesOffline(): void
    {
        $uid = $this->sealedPunch();
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD));

        $response = $this->app()->handle(new Request('GET', '/recibos/' . $uid, [], [], ['oci_sesion' => $cookie]));

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=UTF-8', $response->headers['Content-Type'] ?? '');
        self::assertSame(
            'attachment; filename="recibo-' . $uid . '.json"',
            $response->headers['Content-Disposition'] ?? '',
        );

        // El cuerpo es exactamente el paquete que quedó registrado: ni reordenado ni reindentado.
        $registered = (string) $this->database->pdo()
            ->query('SELECT canonical FROM evidence_bundle LIMIT 1')
            ->fetchColumn();
        self::assertSame($registered, $response->body, 'el fichero servido es el documento registrado');

        /** @var array<string, mixed> $document */
        $document = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('openclockin/evidence/v1', $document['canon']);
        self::assertSame('2026-12-13T14:03:07.123456Z', $document['record']['occurred_at']);
        self::assertSame('2026-12-13T07:47:09.000000Z', $document['seal']['gen_time']);
        self::assertArrayHasKey('gen_time', $document['attests']);
        self::assertArrayHasKey('occurred_at', $document['attests']);

        // Y lo servido se verifica sin base y sin red, como haría un tercero.
        $report = $this->verifier()->verifyDocument($document);
        self::assertSame([], $report['failures']);
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report));
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf(
            $this->verifier()->verifyDocument(EvidenceReceipt::fromJson($response->body)->document()),
        ), 'el fichero descargado se puede volver a leer y verificar');
    }

    public function testAWorkerCannotDownloadSomeoneElsesReceipt(): void
    {
        $foreign = $this->punchOf('EMP-002');
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD));

        $response = $this->app()->handle(new Request('GET', '/recibos/' . $foreign, [], [], ['oci_sesion' => $cookie]));

        self::assertSame(403, $response->status, 'pedir el recibo de otra persona es 403, no un 404 que lo disimule');
        self::assertSame(0, $this->countRows('SELECT count(*) FROM evidence_bundle'), 'un 403 no emite paquete');
    }

    public function testTheAdministratorCanDownloadAnyReceipt(): void
    {
        $foreign = $this->punchOf('EMP-002');
        $cookie = $this->cookieOf($this->login('admin@ixaya.test', self::PASSWORD));

        $response = $this->app()->handle(new Request('GET', '/recibos/' . $foreign, [], [], ['oci_sesion' => $cookie]));

        self::assertSame(200, $response->status);
        /** @var array<string, mixed> $document */
        $document = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('EMP-002', $document['record']['worker_code']);
        self::assertNull($document['seal'], 'una marca sin sellar se sirve con seal = null, no se inventa constancia');
        self::assertSame(
            EvidenceReceipt::WITHOUT_WITNESS,
            EvidenceReceipt::verdictOf($this->verifier()->verifyDocument($document)),
        );
    }

    public function testEveryDownloadIsRegisteredImmutably(): void
    {
        $uid = $this->sealedPunch();
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD));

        foreach ([1, 2] as $time) {
            $response = $this->app()->handle(new Request('GET', '/recibos/' . $uid, [], [], ['oci_sesion' => $cookie]));
            self::assertSame(200, $response->status);
            self::assertSame($time, $this->countRows('SELECT count(*) FROM evidence_bundle'));
        }

        $hashes = $this->database->pdo()
            ->query('SELECT DISTINCT encode(bundle_sha256, \'hex\') FROM evidence_bundle')
            ->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $hashes, 'las dos descargas emiten el mismo paquete: el paquete no depende del momento de la descarga');
    }

    public function testAnUnknownOrMalformedIdentifierIsNotFound(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD));

        foreach (['no-es-un-uuid', $this->newUid()] as $candidate) {
            $response = $this->app()->handle(new Request('GET', '/recibos/' . $candidate, [], [], ['oci_sesion' => $cookie]));
            self::assertSame(404, $response->status, 'identificador: ' . $candidate);
        }

        self::assertSame(0, $this->countRows('SELECT count(*) FROM evidence_bundle'));
    }

    public function testTheReceiptRouteOnlyAnswersGet(): void
    {
        $uid = $this->sealedPunch();
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD));

        $response = $this->app()->handle(new Request('POST', '/recibos/' . $uid, [], [], ['oci_sesion' => $cookie]));

        self::assertSame(405, $response->status);
    }

    /** Marca del fixture, sellada con el token de la TSA local: su hash es el que compromete el token. */
    private function sealedPunch(): string
    {
        $expected = TimestampFixture::expected();
        /** @var array<string, string> $punch */
        $punch = $expected['punch'];
        /** @var array<string, string> $seal */
        $seal = $expected['seal'];

        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch(new \OpenClockIn\PunchRecord(
            $punch['uid'],
            $punch['worker_code'],
            $punch['site_code'],
            $punch['shift_date'],
            $punch['kind'],
            $this->instant($punch['occurred_at']),
            $punch['origin'],
        ));
        $ledger->recordSeal(new SealRecord(
            punchUid: $punch['uid'],
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: $seal['message_imprint'],
            policyOid: $seal['policy_oid'],
            serialNumber: $seal['serial_number'],
            genTime: $this->instant($seal['gen_time']),
        ));

        return $punch['uid'];
    }

    private function punchOf(string $workerCode): string
    {
        $uid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($uid, workerCode: $workerCode));

        return $uid;
    }

    private function verifier(): ChainVerifier
    {
        return new ChainVerifier(
            null,
            new PunchCanonicalizer(),
            new OpensslTimestamp('openssl', TimestampFixture::caFile()),
        );
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    private function login(string $code, string $password): Response
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);
        $csrf = $this->csrfOf($form->body);

        return $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $csrf,
            'codigo' => $code,
            'contrasena' => $password,
        ], ['oci_sesion' => $cookie]));
    }

    private function cookieOf(Response $response): string
    {
        $header = $response->headers['Set-Cookie'] ?? '';
        self::assertMatchesRegularExpression('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header);

        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $matches);

        return $matches[1];
    }

    private function csrfOf(string $html): string
    {
        self::assertMatchesRegularExpression('/name="_csrf" value="([0-9a-f]{64})"/', $html);
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);

        return $matches[1];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
