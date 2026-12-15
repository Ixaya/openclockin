<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Ledger;
use OpenClockIn\Session;
use OpenClockIn\Staff;

/**
 * La capa HTTP de punta a punta, sin servidor web: se arma la petición, se llama a `App`
 * y se mira la respuesta. Cubre lo que la tarjeta pide: entrar, salir, el CSRF, el rol y
 * el alcance de las marcas.
 */
final class HttpAppTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);
    }

    public function testTheLoginFormIsServedWithAHardenedCookie(): void
    {
        $response = $this->app()->handle(new Request('GET', '/entrar'));

        self::assertSame(200, $response->status);
        self::assertStringContainsString('name="_csrf"', $response->body);
        self::assertStringContainsString('name="contrasena"', $response->body);

        $cookie = $response->headers['Set-Cookie'] ?? '';
        self::assertStringContainsString('HttpOnly', $cookie);
        self::assertStringContainsString('SameSite=Lax', $cookie);
        self::assertStringNotContainsString('Secure', $cookie, 'por HTTP no se marca Secure: el navegador no la enviaría');
    }

    public function testOverHttpsTheCookieIsSecure(): void
    {
        $response = $this->app()->handle(new Request('GET', '/entrar', [], [], [], true));

        self::assertStringContainsString('Secure', $response->headers['Set-Cookie'] ?? '');
    }

    public function testTheServerClockTravelsInTheHeaderAndNothingIsCached(): void
    {
        $response = $this->app()->handle(new Request('GET', '/entrar'));

        self::assertSame('no-store', $response->headers['Cache-Control'] ?? '');
        self::assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
            $response->headers['X-Hora-Del-Servidor'] ?? '',
            'la hora la pone PostgreSQL, con microsegundos y en UTC',
        );
    }

    public function testPostingWithoutTheCsrfTokenIsRefused(): void
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            'codigo' => 'EMP-001',
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame(303, $response->status);
        self::assertSame('/entrar?error=csrf', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM session WHERE account_uid IS NOT NULL'));
    }

    public function testTheRightPasswordEntersAndTheWrongOneDoesNot(): void
    {
        $wrong = $this->login('EMP-001', 'otra-cosa');
        self::assertSame(303, $wrong['response']->status);
        self::assertSame('/entrar?error=credenciales', $wrong['response']->headers['Location']);

        $right = $this->login('EMP-001', self::PASSWORD);
        self::assertSame('/panel', $right['response']->headers['Location']);
        self::assertNotSame($wrong['cookie'], $this->cookieOf($right['response']), 'entrar estrena cookie');

        $panel = $this->get('/panel', $this->cookieOf($right['response']));
        self::assertSame(200, $panel->status);
        self::assertStringContainsString('EMP-001', $panel->body);
    }

    public function testFiveWrongPasswordsThroughTheFormLockTheAccount(): void
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);
        $csrf = $this->csrfOf($form->body);

        for ($i = 1; $i <= 5; $i++) {
            $attempt = $this->app()->handle(new Request('POST', '/entrar', [], [
                '_csrf' => $csrf,
                'codigo' => 'EMP-001',
                'contrasena' => 'mala',
            ], ['oci_sesion' => $cookie]));
            self::assertSame('/entrar?error=credenciales', $attempt->headers['Location']);
        }

        $blocked = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $csrf,
            'codigo' => 'EMP-001',
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame('/entrar?error=bloqueo', $blocked->headers['Location']);
    }

    public function testLogoutNeedsTheCsrfTokenAndThenEndsTheSession(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);
        $panel = $this->get('/panel', $cookie);
        $csrf = $this->csrfOf($panel->body);

        $withoutCsrf = $this->app()->handle(new Request('POST', '/salir', [], [], ['oci_sesion' => $cookie]));
        self::assertSame(303, $withoutCsrf->status, 'sin CSRF no se cierra nada');
        self::assertSame(1, $this->countRows('SELECT count(*) FROM session WHERE account_uid IS NOT NULL'));

        $logout = $this->app()->handle(new Request('POST', '/salir', [], ['_csrf' => $csrf], ['oci_sesion' => $cookie]));
        self::assertSame('/entrar', $logout->headers['Location']);
        self::assertStringContainsString('Max-Age=0', $logout->headers['Set-Cookie'] ?? '', 'la cookie se borra');
        self::assertSame(0, $this->countRows('SELECT count(*) FROM session'));

        $after = $this->get('/panel', $cookie);
        self::assertSame('/entrar?motivo=sesion', $after->headers['Location']);
    }

    public function testAWorkerCannotOpenTheAdministrationScreens(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);

        self::assertSame(403, $this->get('/admin/trabajadores', $cookie)->status);
        self::assertSame(403, $this->get('/admin/centros', $cookie)->status);
    }

    public function testAnAdministratorCreatesAPersonFromTheForm(): void
    {
        $cookie = $this->cookieOf($this->login('admin@ixaya.test', self::PASSWORD)['response']);
        $csrf = $this->csrfOf($this->get('/admin/trabajadores', $cookie)->body);

        $created = $this->app()->handle(new Request('POST', '/admin/trabajadores', [], [
            '_csrf' => $csrf,
            'codigo' => 'EMP-010',
            'nombre' => 'Persona de Prueba',
            'acceso' => '',
            'rol' => 'worker',
            'contrasena' => self::PASSWORD,
            'pin' => '9876',
        ], ['oci_sesion' => $cookie]));

        self::assertSame(303, $created->status);
        self::assertSame('/admin/trabajadores?error=alta', $created->headers['Location']);
        self::assertSame(1, $this->countRows("SELECT count(*) FROM worker WHERE code = 'EMP-010'"));
        self::assertSame(1, $this->countRows("SELECT count(*) FROM account WHERE code = 'EMP-010'"));

        $duplicate = $this->app()->handle(new Request('POST', '/admin/trabajadores', [], [
            '_csrf' => $csrf,
            'codigo' => 'EMP-010',
            'nombre' => 'Otra Persona',
            'acceso' => '',
            'rol' => 'worker',
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame('/admin/trabajadores?error=existe', $duplicate->headers['Location']);
    }

    public function testAGetOnAPostOnlyPathIsMethodNotAllowed(): void
    {
        self::assertSame(405, $this->app()->handle(new Request('GET', '/salir'))->status);
    }

    public function testAWorkerCannotReadAnotherWorkerCodeOverHttp(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);

        self::assertSame(403, $this->get('/marcas?worker_code=EMP-002', $cookie)->status);

        $own = $this->get('/marcas', $cookie);
        self::assertSame(200, $own->status);
        // Salir se pinta en todas las páginas: si el token falta, el botón no funciona.
        self::assertMatchesRegularExpression('/name="_csrf" value="[0-9a-f]{64}"/', $own->body);
    }

    public function testAnAdministratorComingFromTheMenuGetsTheMarksPageAndNotAnError(): void
    {
        // G5: el menú de administración tiene `<a href="/marcas">Marcas</a>`. Un admin no
        // está enlazado a una persona que fiche, así que sin código pedido la página tiene
        // que pedir de quién —no contestar 400 con «Sin marcas que mostrar».
        $cookie = $this->cookieOf($this->login('admin@ixaya.test', self::PASSWORD)['response']);

        $page = $this->get('/marcas', $cookie);

        self::assertSame(200, $page->status, 'un enlace del menú no puede llevar a una página de error');
        self::assertStringContainsString('name="worker_code"', $page->body, 'la página no pide de quién');
        self::assertStringContainsString('Escribe el código del trabajador', $page->body);
        self::assertStringNotContainsString('Sin marcas que mostrar', $page->body);
        self::assertStringNotContainsString('<tr><td>', $page->body, 'no inventa marcas que nadie pidió');
    }

    public function testAnAdministratorSeesTheMarksOfTheCodeTheyAskFor(): void
    {
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($this->newUid()));

        $cookie = $this->cookieOf($this->login('admin@ixaya.test', self::PASSWORD)['response']);
        $page = $this->get('/marcas?worker_code=EMP-001', $cookie);

        self::assertSame(200, $page->status);
        self::assertStringContainsString('EMP-001', $page->body);
        self::assertSame(1, substr_count($page->body, '<tr><td>'), 'la marca de la persona consultada');
    }

    public function testThePanelShowsOnlyTheMarksOfTheSignedInWorker(): void
    {
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => 'EMP-002', ':name' => 'Segunda Persona de Prueba']);

        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($this->newUid()));
        $ledger->appendPunch($this->punch($this->newUid(), workerCode: 'EMP-002'));

        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);
        $panel = $this->get('/panel', $cookie);

        self::assertSame(1, substr_count($panel->body, '<tr><td>'), 'sólo la marca propia');
        self::assertStringNotContainsString('EMP-002', $panel->body);
    }

    public function testDeactivatingAWorkerCutsTheOpenSession(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);
        self::assertSame(200, $this->get('/panel', $cookie)->status);

        (new Staff($this->database->pdo()))->setWorkerActive('EMP-001', false);

        self::assertSame('/entrar?motivo=sesion', $this->get('/panel', $cookie)->headers['Location']);
    }

    public function testHealthIsPublicAndReadsTheDatabaseClock(): void
    {
        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertSame(200, $response->status);
        /** @var array{ok: bool, ahora_utc: string} $data */
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($data['ok']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', $data['ahora_utc']);
    }

    public function testAnUnknownRouteIsNotFound(): void
    {
        self::assertSame(404, $this->app()->handle(new Request('GET', '/no-existe'))->status);
    }

    public function testTheCookieIsNotReemittedOnEveryRequest(): void
    {
        $cookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);

        $panel = $this->get('/panel', $cookie);

        self::assertSame(200, $panel->status);
        self::assertArrayNotHasKey('Set-Cookie', $panel->headers, 'una sesión viva no reemite cookie en cada petición');
    }

    public function testThePasswordResetFromTheAdminFormClosesTheWorkerSession(): void
    {
        $workerCookie = $this->cookieOf($this->login('EMP-001', self::PASSWORD)['response']);
        $adminCookie = $this->cookieOf($this->login('admin@ixaya.test', self::PASSWORD)['response']);
        $csrf = $this->csrfOf($this->get('/admin/trabajadores', $adminCookie)->body);

        $response = $this->app()->handle(new Request('POST', '/admin/trabajadores/EMP-001/clave', [], [
            '_csrf' => $csrf,
            'contrasena' => 'clave-nueva-de-prueba',
        ], ['oci_sesion' => $adminCookie]));

        self::assertSame('/admin/trabajadores?error=cambio', $response->headers['Location']);
        self::assertSame('/entrar?motivo=sesion', $this->get('/panel', $workerCookie)->headers['Location']);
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
     * @return array{response: Response, cookie: string, csrf: string}
     */
    private function login(string $code, string $password): array
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);
        $csrf = $this->csrfOf($form->body);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $csrf,
            'codigo' => $code,
            'contrasena' => $password,
        ], ['oci_sesion' => $cookie]));

        return ['response' => $response, 'cookie' => $cookie, 'csrf' => $csrf];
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
        self::assertMatchesRegularExpression('/name="_csrf" value="([0-9a-f]{64})"/', $html, 'el formulario tiene que traer su CSRF');
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);

        return $matches[1];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
