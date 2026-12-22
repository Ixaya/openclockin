<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Alternativa;
use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Session;

/**
 * El camino HTTP del registro alternativo, medido como lo usa el terminal y la pantalla:
 *
 *  · `POST /api/alternativos` exige token de terminal y firma por evento; 5 eventos entran
 *    una sola vez y un segundo envío contesta «duplicadas» sin crear filas;
 *  · `/admin/alternativas`, `/marcas` y el documento de la Disposición Cuarta muestran la
 *    marca como alternativa, con su desvío;
 *  · sin sesión no se exporta el registro; un trabajador no exporta el de otra persona.
 */
final class AlternativaHttpTest extends LedgerTestCase
{
    private const CLAVE = 'clave-de-prueba-de-alternativos';
    private const TOKEN = 'token-de-terminal-de-prueba';
    private const PASSWORD = 'clave-de-prueba';

    private string|false $claveAnterior;
    private string|false $tokenAnterior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claveAnterior = getenv('OPENCLOCKIN_ALTERNATIVE_KEY');
        $this->tokenAnterior = getenv('OPENCLOCKIN_ALTERNATIVE_TOKEN');
        putenv('OPENCLOCKIN_ALTERNATIVE_KEY=' . self::CLAVE);
        putenv('OPENCLOCKIN_ALTERNATIVE_TOKEN=' . self::TOKEN);

        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->seedAdmin('admin', self::PASSWORD);
    }

    protected function tearDown(): void
    {
        putenv($this->claveAnterior === false
            ? 'OPENCLOCKIN_ALTERNATIVE_KEY'
            : 'OPENCLOCKIN_ALTERNATIVE_KEY=' . $this->claveAnterior);
        putenv($this->tokenAnterior === false
            ? 'OPENCLOCKIN_ALTERNATIVE_TOKEN'
            : 'OPENCLOCKIN_ALTERNATIVE_TOKEN=' . $this->tokenAnterior);
        parent::tearDown();
    }

    public function testWithoutTheTerminalTokenNothingIsAccepted(): void
    {
        $response = $this->post([$this->evento()], 'otro-token');

        self::assertSame(401, $response->status);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testFiveOfflineMarksEnterOnceAndTheSecondDeliveryIsDuplicate(): void
    {
        $eventos = [];
        foreach (['entrada', 'comida_inicio', 'comida_fin', 'pausa_inicio', 'salida'] as $indice => $tipo) {
            $eventos[] = $this->evento([
                'tipo' => $tipo,
                'occurred_at' => sprintf('2026-12-13T14:%02d:07.123456Z', $indice),
                'captured_at' => sprintf('2026-12-13T14:%02d:07.123456Z', $indice + 10),
            ]);
        }

        $primera = $this->post($eventos);
        self::assertSame(200, $primera->status);
        $cuerpo = $this->json($primera);
        self::assertCount(5, $cuerpo['incorporadas']);
        self::assertSame([], $cuerpo['rechazadas']);
        self::assertSame(5, $this->countRows('SELECT count(*) FROM punch'));

        $segunda = $this->post($eventos);
        self::assertSame(200, $segunda->status);
        $cuerpo = $this->json($segunda);
        self::assertSame([], $cuerpo['incorporadas']);
        self::assertCount(5, $cuerpo['duplicadas']);
        self::assertSame(5, $this->countRows('SELECT count(*) FROM punch'), 'el reenvío no crea una sola fila');

        foreach ($eventos as $evento) {
            $guardada = $this->database->pdo()->prepare(
                'SELECT to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')
                   FROM punch WHERE uid = :uid'
            );
            $guardada->execute([':uid' => $evento['event_uid']]);
            self::assertSame($evento['occurred_at'], $guardada->fetchColumn(), 'hora original intacta');
        }
    }

    public function testWithoutTheKeyTheEndpointSaysSoInsteadOfAcceptingUnsignedEvents(): void
    {
        putenv('OPENCLOCKIN_ALTERNATIVE_KEY=');

        $response = $this->post([$this->evento()]);

        self::assertSame(503, $response->status);
        self::assertSame('sin_clave', $this->json($response)['error']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testThePanelAndTheMarksScreenShowTheAlternativeWithItsSkew(): void
    {
        $evento = $this->evento();
        $this->post([$evento]);

        $cookie = $this->login('admin');
        $panel = $this->app()->handle(new Request('GET', '/admin/alternativas', [], [], ['oci_sesion' => $cookie]));
        self::assertSame(200, $panel->status);
        self::assertStringContainsString('Registro alternativo', $panel->body);
        self::assertStringContainsString('incorporada', $panel->body);
        self::assertStringContainsString('+600 s', $panel->body);
        self::assertStringContainsString('KIOSCO-1', $panel->body);

        $marcas = $this->app()->handle(new Request('GET', '/marcas', ['worker_code' => 'EMP-001'], [], ['oci_sesion' => $cookie]));
        self::assertSame(200, $marcas->status);
        self::assertStringContainsString('terminal · alternativa (+600 s de reloj)', $marcas->body);
    }

    public function testTheDispositionCuartaDocumentDeclaresTheAlternativeRecord(): void
    {
        $evento = $this->evento();
        $this->post([$evento]);

        $cookie = $this->login('admin');
        $consulta = ['desde' => '2026-12-13', 'hasta' => '2026-12-13'];

        $csv = $this->app()->handle(new Request('GET', '/registro.csv', $consulta, [], ['oci_sesion' => $cookie]));
        self::assertSame(200, $csv->status);
        self::assertStringContainsString('origen_registro;desvio_reloj_segundos', $csv->body);
        self::assertStringContainsString(';terminal;alternativo;600;', $csv->body);

        $json = $this->app()->handle(new Request('GET', '/registro.json', $consulta, [], ['oci_sesion' => $cookie]));
        self::assertSame(200, $json->status);
        $documento = $this->json($json);
        self::assertSame(1, $documento['resumen']['alternativos']);
        self::assertSame('alternativo', $documento['registros'][0]['origen_registro']);
        self::assertSame(600, $documento['registros'][0]['desvio_reloj_segundos']);
        self::assertSame($evento['occurred_at'], $documento['registros'][0]['hora_utc']);
        self::assertStringContainsString('Disposición Cuarta', $documento['fundamento']);
    }

    public function testWithoutASessionTheRegisterIsNotExported(): void
    {
        $response = $this->app()->handle(new Request('GET', '/registro.csv', ['desde' => '2026-12-13', 'hasta' => '2026-12-13']));

        self::assertSame(303, $response->status);
        self::assertSame('/entrar?motivo=sesion', $response->headers['Location']);
    }

    public function testAWorkerCannotExportAnotherPersonsRegister(): void
    {
        $this->database->pdo()->exec("INSERT INTO worker (code, full_name) VALUES ('EMP-002', 'Otra Persona')");
        $cookie = $this->login('EMP-001');

        $response = $this->app()->handle(new Request('GET', '/registro.csv', [
            'desde' => '2026-12-13',
            'hasta' => '2026-12-13',
            'trabajador' => 'EMP-002',
        ], [], ['oci_sesion' => $cookie]));

        self::assertSame(403, $response->status);
    }

    public function testTheAlternativeEndpointIsPostOnly(): void
    {
        self::assertSame(405, $this->app()->handle(new Request('GET', '/api/alternativos'))->status);
    }

    /** @param list<array<string, mixed>> $eventos */
    private function post(array $eventos, string $token = self::TOKEN): Response
    {
        return $this->app()->handle(new Request(
            'POST',
            '/api/alternativos',
            [],
            [],
            [],
            false,
            (string) json_encode(['eventos' => $eventos], JSON_THROW_ON_ERROR),
            ['x-terminal-token' => $token, 'content-type' => 'application/json'],
        ));
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $decoded = json_decode($response->body, true, 64, JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function login(string $code): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $this->csrfOf($form->body),
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame('/panel', $response->headers['Location'], 'la prueba necesita sesión de ' . $code);

        return $this->cookieOf($response);
    }

    private function cookieOf(Response $response): string
    {
        $header = $response->headers['Set-Cookie'] ?? '';
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'la respuesta tenía que emitir cookie: ' . $header);

        return $matches[1];
    }

    private function csrfOf(string $html): string
    {
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'el formulario tiene que traer CSRF');

        return $matches[1];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }

    /**
     * @param array<string, mixed> $cambios
     * @return array<string, mixed>
     */
    private function evento(array $cambios = []): array
    {
        $evento = array_merge([
            'event_uid' => $this->newUid(),
            'terminal_code' => 'KIOSCO-1',
            'worker_code' => 'EMP-001',
            'site_code' => 'MTY-01',
            'tipo' => 'entrada',
            'occurred_at' => '2026-12-13T14:03:07.123456Z',
            'captured_at' => '2026-12-13T14:13:07.123456Z',
            'clock_reference_at' => '2026-12-13T13:50:00.000000Z',
            'clock_offset_seconds' => 600,
            'source' => Alternativa::SOURCE_KIOSK,
        ], $cambios);

        $evento['signature'] = Alternativa::firmar($evento, self::CLAVE);

        return $evento;
    }
}
