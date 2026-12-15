<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Ledger;
use OpenClockIn\PunchRecord;
use OpenClockIn\Session;

/**
 * Las dos rutas JSON del portal administrativo: `/api/admin/portal` y `/api/informe`.
 *
 * Lo que se prueba aquí es la capa HTTP —códigos, cabeceras, forma del cuerpo y quién puede
 * leerlo—, no el cálculo: los números están escritos a mano igual que en `InformeTest` y
 * `PortalTest`, porque son los mismos.
 *
 * Un cliente JSON no entiende un `303` a un formulario: sin sesión la respuesta es `401`, y
 * pedir lo que el rol no alcanza es `403`. Las dos cosas se prueban.
 */
final class PortalHttpTest extends LedgerTestCase
{
    private const ZONA = 'MTY-01';
    private const CLAVE = 'clave-de-prueba';

    public function testThePortalIsServedAsJsonWithoutASessionBeingRequiredToAsk(): void
    {
        $response = $this->app()->handle(new Request('GET', '/api/admin/portal', ['dia' => '2026-12-13']));

        self::assertSame(401, $response->status, 'sin sesión se dice, no se redirige');
        self::assertSame('application/json; charset=UTF-8', $response->headers['Content-Type'] ?? '');
        self::assertSame(['error' => 'sesion'], ['error' => $this->body($response)['error'] ?? null]);
    }

    public function testThePortalSaysWhoIsInShiftToday(): void
    {
        $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13'); // 09:00
        $cookie = $this->loginAs('supervisora', 'EMP-001', 'supervisor');

        $response = $this->app()->handle(new Request(
            'GET',
            '/api/admin/portal',
            ['dia' => '2026-12-13'],
            [],
            [Session::COOKIE_NAME => $cookie],
        ));

        self::assertSame(200, $response->status);
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? '');
        self::assertArrayHasKey('X-Hora-Del-Servidor', $response->headers);

        $portal = $this->body($response);
        self::assertSame('2026-12-13', $portal['dia']);
        self::assertSame(1, $portal['totales']['enTurno']);

        /** @var list<array<string, mixed>> $trabajadores */
        $trabajadores = $portal['trabajadores'];
        self::assertSame('EMP-001', $trabajadores[0]['codigo']);
        self::assertSame('en_turno', $trabajadores[0]['estado']);
        self::assertSame('09:00', $trabajadores[0]['entrada']);
    }

    public function testAWorkerGetsA403AndNoData(): void
    {
        $cookie = $this->loginAs('EMP-001', 'EMP-001', 'worker');

        $response = $this->app()->handle(new Request(
            'GET',
            '/api/admin/portal',
            [],
            [],
            [Session::COOKIE_NAME => $cookie],
        ));

        self::assertSame(403, $response->status);
        $body = $this->body($response);
        self::assertSame('permiso', $body['error'] ?? null);
        self::assertArrayNotHasKey('trabajadores', $body, 'un 403 no lleva datos');
    }

    public function testAnImpossibleDayIsA400AndNotAnEmptyDay(): void
    {
        $cookie = $this->loginAs('supervisora', 'EMP-001', 'supervisor');

        $response = $this->app()->handle(new Request(
            'GET',
            '/api/admin/portal',
            ['dia' => '2026-02-30'],
            [],
            [Session::COOKIE_NAME => $cookie],
        ));

        self::assertSame(400, $response->status);
        self::assertSame('datos', $this->body($response)['error'] ?? null);
    }

    public function testTheReportIsServedAsJsonWithTheSameNumbersAsTheScreen(): void
    {
        $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13'); // 09:00
        $this->marca('out', '2026-12-14T00:00:00.000000Z', '2026-12-13'); // 18:00 ⇒ 9 h
        $cookie = $this->loginAs('supervisora', 'EMP-001', 'supervisor');

        $response = $this->app()->handle(new Request(
            'GET',
            '/api/informe',
            ['desde' => '2026-12-13', 'hasta' => '2026-12-13'],
            [],
            [Session::COOKIE_NAME => $cookie],
        ));

        self::assertSame(200, $response->status);
        self::assertSame('application/json; charset=UTF-8', $response->headers['Content-Type'] ?? '');

        $informe = $this->body($response);
        self::assertSame(['desde' => '2026-12-13', 'hasta' => '2026-12-13'], [
            'desde' => $informe['periodo']['desde'],
            'hasta' => $informe['periodo']['hasta'],
        ]);
        self::assertSame(32400, $informe['totales']['segundos'], '09:00 a 18:00 son nueve horas');

        /** @var list<array<string, mixed>> $trabajadores */
        $trabajadores = $informe['trabajadores'];
        self::assertSame('9:00', $trabajadores[0]['hhmm']);
        self::assertSame('09:00', $trabajadores[0]['dias'][0]['entrada']);
        self::assertSame('18:00', $trabajadores[0]['dias'][0]['salida']);

        // Las etiquetas de las incidencias las publica la pieza del informe, no la pantalla.
        self::assertSame('jornada incompleta', $informe['incidencias_etiqueta']['jornada_incompleta'] ?? null);
    }

    public function testTheReportOfAnotherWorkerIsA403ForAWorker(): void
    {
        $this->database->pdo()->exec("INSERT INTO worker (code, full_name) VALUES ('EMP-002', 'Trabajador de Prueba')");
        $cookie = $this->loginAs('EMP-001', 'EMP-001', 'worker');

        $response = $this->app()->handle(new Request(
            'GET',
            '/api/informe',
            ['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'trabajador' => 'EMP-002'],
            [],
            [Session::COOKIE_NAME => $cookie],
        ));

        self::assertSame(403, $response->status);
        self::assertSame('permiso', $this->body($response)['error'] ?? null);
    }

    public function testTheReportWithoutASessionIsA401(): void
    {
        $response = $this->app()->handle(new Request('GET', '/api/informe'));

        self::assertSame(401, $response->status);
        self::assertSame('sesion', $this->body($response)['error'] ?? null);
    }

    /* ------------------------------------------------------------------ apoyo */

    private function app(): App
    {
        return new App($this->database->pdo(), dirname(__DIR__) . '/db/migrations');
    }

    /** Guarda una marca por el libro, como la guardaría quien ficha. */
    private function marca(string $kind, string $occurredAt, string $shiftDate): void
    {
        (new Ledger($this->database->pdo()))->appendPunch(new PunchRecord(
            $this->newUid(),
            'EMP-001',
            self::ZONA,
            $shiftDate,
            $kind,
            $this->instant($occurredAt),
            'web',
        ));
    }

    /**
     * Entra por el formulario del API y devuelve la cookie de sesión: la sesión es suya, no
     * de esta prueba.
     */
    private function loginAs(string $loginCode, string $workerCode, string $role): string
    {
        $this->database->seedAccount($workerCode, self::CLAVE, $role, $loginCode);

        // La sesión y el `_csrf` son del API: se entra con la cookie anónima del formulario,
        // igual que un navegador, y se usa la cookie nueva que emite el acceso.
        $formulario = $this->app()->handle(new Request('GET', '/entrar'));
        $anonima = $this->cookieOf($formulario);
        $csrf = $this->csrfOf($formulario->body);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $csrf,
            'codigo' => $loginCode,
            'contrasena' => self::CLAVE,
        ], [Session::COOKIE_NAME => $anonima]));

        self::assertSame(303, $response->status, 'el acceso no redirigió');
        self::assertSame('/panel', $response->headers['Location'] ?? '', 'no se abrió sesión: ' . ($response->headers['Location'] ?? ''));

        return $this->cookieOf($response);
    }

    private function cookieOf(\OpenClockIn\Http\Response $response): string
    {
        $header = $response->headers['Set-Cookie'] ?? '';
        self::assertMatchesRegularExpression(
            '/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/',
            $header,
            'la respuesta tenía que emitir la cookie de sesión: ' . $header,
        );
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $partes);

        return $partes[1];
    }

    private function csrfOf(string $html): string
    {
        preg_match('/name="_csrf" value="([^"]+)"/', $html, $partes);
        self::assertNotEmpty($partes[1] ?? '', 'la página no trae _csrf');

        return $partes[1];
    }

    /** @return array<string, mixed> */
    private function body(\OpenClockIn\Http\Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }
}
