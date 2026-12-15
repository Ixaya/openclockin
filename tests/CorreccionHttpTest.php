<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\ChainVerifier;
use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Ledger;
use OpenClockIn\Session;

/**
 * Criterio de aceptación de la pieza 8 por la puerta HTTP, sin servidor web:
 *
 *  · `POST /corregir-marca` escribe por el libro y deja la cadena verificando;
 *  · una corrección sin motivo se rechaza y no escribe nada;
 *  · el autor guardado es el de la sesión aunque el formulario diga otro nombre;
 *  · un trabajador no corrige sus propias marcas (403);
 *  · la pantalla muestra quién corrigió y por qué, y no ofrece editar ni borrar nada.
 */
final class CorreccionHttpTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';
    private const MOTIVO = 'El reloj del centro iba dos minutos atrasado';
    private const SUPERVISOR = 'supervisora@ixaya.test';

    private string $mark = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => 'EMP-002', ':name' => 'Segunda Trabajadora de Prueba']);
        $this->database->seedAccount('EMP-002', self::PASSWORD, 'supervisor', self::SUPERVISOR);

        $this->mark = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->mark));
    }

    public function testASupervisorCorrectsAMarkAndTheChainStillVerifies(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);
        $screen = $this->get('/corregir-marca?worker_code=EMP-001&dia=2026-12-13', $cookie);

        self::assertSame(200, $screen->status);
        self::assertStringContainsString('name="marca" value="' . $this->mark . '"', $screen->body, 'el formulario apunta a la marca');

        $response = $this->corregir($cookie, $this->csrfOf($screen->body), [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
        ]);

        self::assertSame(303, $response->status, 'un F5 no puede repetir la corrección');
        self::assertMatchesRegularExpression(
            '#^/corregir-marca\?error=corregida&worker_code=EMP-001&dia=2026-12-13&marca=[0-9a-f-]{36}$#',
            (string) ($response->headers['Location'] ?? ''),
        );

        self::assertSame(2, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch_correction'));
        self::assertSame(
            self::SUPERVISOR,
            (string) $this->database->pdo()
                ->query('SELECT author FROM punch_correction')->fetchColumn(),
        );

        $report = (new ChainVerifier($this->database->pdo()))->verifyAll();
        self::assertSame([], $report['failures']);
        self::assertSame(2, $report['totals']['punches']);
        self::assertSame(1, $report['totals']['corrections']);
    }

    public function testACorrectionWithoutAReasonIsRejectedOverHttp(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);

        $response = $this->corregir($cookie, $this->csrfOf($this->get('/panel', $cookie)->body), [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => '   ',
        ]);

        self::assertSame(303, $response->status);
        self::assertSame(
            '/corregir-marca?error=motivo&worker_code=EMP-001&dia=2026-12-13',
            $response->headers['Location'] ?? '',
        );
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'), 'sin motivo no se escribe nada');
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch_correction'));
    }

    public function testTheAuthorIsTheSessionEvenIfTheFormSaysAnotherName(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);

        $response = $this->corregir($cookie, $this->csrfOf($this->get('/panel', $cookie)->body), [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
            'autor' => 'jefa-falsa@ejemplo.mx',
            'author' => 'jefa-falsa@ejemplo.mx',
        ]);

        self::assertSame(303, $response->status);
        self::assertSame(
            self::SUPERVISOR,
            (string) $this->database->pdo()->query('SELECT author FROM punch_correction')->fetchColumn(),
            'el autor se toma de la sesión, no del formulario',
        );
    }

    public function testAWorkerCannotCorrectEvenTheirOwnMarks(): void
    {
        $cookie = $this->entrar('EMP-001');
        $csrf = $this->csrfOf($this->get('/panel', $cookie)->body);

        self::assertSame(403, $this->get('/corregir-marca?worker_code=EMP-001&dia=2026-12-13', $cookie)->status);

        $response = $this->corregir($cookie, $csrf, [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
        ]);

        self::assertSame(403, $response->status, 'quien ficha no corrige sus propias marcas');
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch_correction'));
    }

    public function testAMarkAlreadyCorrectedIsNotCorrectedAgainThroughTheForm(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);
        $csrf = $this->csrfOf($this->get('/panel', $cookie)->body);

        $this->corregir($cookie, $csrf, [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
        ]);

        $again = $this->corregir($cookie, $csrf, [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:01',
            'motivo' => 'Segunda corrección del mismo original',
        ]);

        self::assertSame(303, $again->status, 'la pantalla contesta, no revienta con un 500');
        self::assertSame(
            '/corregir-marca?error=yacorregida&worker_code=EMP-001&dia=2026-12-13',
            $again->headers['Location'] ?? '',
        );
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch_correction'));
    }

    public function testTheScreenShowsWhoCorrectedAndWhyAndOffersNoEditOrDelete(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);
        $this->corregir($cookie, $this->csrfOf($this->get('/panel', $cookie)->body), [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
        ]);

        $screen = $this->get('/corregir-marca?worker_code=EMP-001&dia=2026-12-13', $cookie);

        self::assertSame(200, $screen->status);
        self::assertStringContainsString(self::MOTIVO, $screen->body, 'la pantalla muestra el motivo');
        self::assertStringContainsString(self::SUPERVISOR, $screen->body, 'la pantalla muestra el autor');
        self::assertStringContainsString('corregida', $screen->body);
        self::assertStringContainsString('14:03', $screen->body, 'la hora corregida es la del centro');

        // Todo formulario que escribe en esta pantalla va a /corregir-marca: no hay ninguna
        // dirección para editar ni para borrar una marca, que es justo lo que la base prohíbe.
        preg_match_all('#<form[^>]*method="post"[^>]*action="([^"]*)"#i', $screen->body, $matches);
        // `/salir` es el botón de la cabecera; no toca marcas.
        $targets = array_values(array_unique(array_diff($matches[1], ['/salir'])));
        self::assertSame(['/corregir-marca'], $targets, 'la pantalla no ofrece editar ni borrar marcas');

        // Una vez corregida, la marca original ya no ofrece formulario: se corrige el último
        // eslabón, que es la marca que la sustituye.
        self::assertSame(1, substr_count($screen->body, '<form method="post" action="/corregir-marca">'));
    }

    public function testTheScreenOpensTheLastDayWithMarksByDefault(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);

        $screen = $this->get('/corregir-marca?worker_code=EMP-001', $cookie);

        self::assertSame(200, $screen->status);
        self::assertStringContainsString('2026-12-13', $screen->body, 'el día por defecto es el último con marcas');
        self::assertStringContainsString('name="marca" value="' . $this->mark . '"', $screen->body);
    }

    public function testPostingWithoutTheCsrfTokenIsRefused(): void
    {
        $cookie = $this->entrar(self::SUPERVISOR);

        $response = $this->app()->handle(new Request('POST', '/corregir-marca', [], [
            'marca' => $this->mark,
            'tipo' => 'entrada',
            'hora' => '14:03',
            'motivo' => self::MOTIVO,
            'worker_code' => 'EMP-001',
            'dia' => '2026-12-13',
        ], ['oci_sesion' => $cookie]));

        self::assertSame(303, $response->status);
        self::assertSame(
            '/corregir-marca?error=csrf&worker_code=EMP-001&dia=2026-12-13',
            $response->headers['Location'] ?? '',
        );
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch_correction'));
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    private function get(string $path, string $cookie): Response
    {
        $query = [];
        $target = $path;
        if (str_contains($path, '?')) {
            [$target, $raw] = explode('?', $path, 2);
            parse_str($raw, $query);
        }

        return $this->app()->handle(new Request('GET', $target, $query, [], ['oci_sesion' => $cookie]));
    }

    /**
     * Envía el formulario de corrección como lo haría la pantalla: el `worker_code` y el
     * `dia` de la búsqueda viajan ocultos para volver a la misma tabla.
     *
     * @param array<string, string> $fields
     */
    private function corregir(string $cookie, string $csrf, array $fields): Response
    {
        return $this->app()->handle(new Request('POST', '/corregir-marca', [], $fields + [
            '_csrf' => $csrf,
            'worker_code' => 'EMP-001',
            'dia' => '2026-12-13',
        ], ['oci_sesion' => $cookie]));
    }

    private function entrar(string $code): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $this->csrfOf($form->body),
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame('/panel', $response->headers['Location'] ?? '', 'no se pudo entrar como ' . $code);

        return $this->cookieOf($response);
    }

    private function cookieOf(Response $response): string
    {
        $header = $response->headers['Set-Cookie'] ?? '';
        self::assertMatchesRegularExpression(
            '/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/',
            $header,
            'la respuesta tenía que emitir la cookie de sesión: ' . $header,
        );
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $matches);

        return $matches[1];
    }

    private function csrfOf(string $html): string
    {
        self::assertMatchesRegularExpression(
            '/name="_csrf" value="([0-9a-f]{64})"/',
            $html,
            'la página tiene que traer su CSRF',
        );
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);

        return $matches[1];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
