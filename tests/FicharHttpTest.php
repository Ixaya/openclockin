<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use DateTimeImmutable;
use DateTimeZone;
use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Session;
use OpenClockIn\Staff;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * `POST /fichar` de punta a punta, por la capa HTTP y sin servidor web: se arma la
 * petición, se llama a `App` y se mira lo que quedó en la base.
 *
 * Cubre lo que la tarjeta exige como aceptación: la fila con `canonical` y `record_hash`
 * (y `bin/verify-chain` en 0), el mismo `_idem` dos veces sin segunda marca, y la hora del
 * servidor aunque el formulario mienta.
 */
final class FicharHttpTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
    }

    public function testPostingWithoutASessionGoesToTheLogin(): void
    {
        $response = $this->app()->handle(new Request('POST', '/fichar', [], [
            'tipo' => 'entrada',
            '_idem' => 'idem-sin-sesion',
        ]));

        self::assertSame(303, $response->status);
        self::assertSame('/entrar?motivo=sesion', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'), 'sin sesión no se escribe nada');
    }

    public function testPostingWithoutTheCsrfTokenIsRefused(): void
    {
        $cookie = $this->login();

        $response = $this->app()->handle(new Request('POST', '/fichar', [], [
            'tipo' => 'entrada',
            '_idem' => 'idem-sin-csrf',
        ], ['oci_sesion' => $cookie]));

        self::assertSame(303, $response->status);
        self::assertSame('/fichar?error=csrf', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testAnUnknownTypeIsRefused(): void
    {
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);

        $response = $this->post($cookie, ['_csrf' => $csrf, '_idem' => 'idem-tipo', 'tipo' => 'telepatia']);

        self::assertSame(303, $response->status);
        self::assertSame('/fichar?error=tipo', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testAPunchLeavesARowThatTheChainVerifierAccepts(): void
    {
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);

        $response = $this->post($cookie, ['_csrf' => $csrf, '_idem' => 'idem-cadena', 'tipo' => 'entrada']);

        self::assertSame(303, $response->status);
        self::assertMatchesRegularExpression(
            '#^/fichar\?marca=[0-9a-f-]{36}$#',
            $response->headers['Location'] ?? '',
            'la marca nueva se confirma en su propia URL: ' . ($response->headers['Location'] ?? ''),
        );
        preg_match('/marca=([0-9a-f-]{36})/', (string) $response->headers['Location'], $matches);

        $row = $this->database->pdo()->query(
            'SELECT encode(record_hash, \'hex\') AS hash, canonical, length(canonical) AS len FROM punch'
        )->fetch();
        self::assertIsArray($row);
        self::assertSame(64, strlen((string) $row['hash']));
        self::assertSame(hash('sha256', (string) $row['canonical']), (string) $row['hash']);
        self::assertGreaterThan(0, (int) $row['len'], 'el documento canónico se guarda con la marca');

        $verified = $this->runVerifyChain();
        self::assertSame(0, $verified['exit'], 'bin/verify-chain tenía que salir 0: ' . $verified['output']);
        self::assertStringContainsString($matches[1], $verified['output']);
        self::assertStringContainsString('0 fallos', $verified['output']);
    }

    public function testTwoPostsWithTheSameIdemGiveTheSameMarkAndOneRow(): void
    {
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);
        $form = ['_csrf' => $csrf, '_idem' => 'idem-doble-clic', 'tipo' => 'entrada'];

        $first = $this->post($cookie, $form);
        $second = $this->post($cookie, $form);

        self::assertMatchesRegularExpression('#^/fichar\?marca=[0-9a-f-]{36}$#', (string) $first->headers['Location']);
        self::assertSame(
            $first->headers['Location'] . '&duplicada=1',
            $second->headers['Location'],
            'el mismo _idem contesta la misma marca',
        );
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch_idem'));
    }

    public function testAFormThatLiesAboutTheHourDoesNotChangeTheStoredInstant(): void
    {
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);

        $response = $this->post($cookie, [
            '_csrf' => $csrf,
            '_idem' => 'idem-hora-mentida',
            'tipo' => 'entrada',
            // Todo esto es lo que un formulario manipulado intentaría colar. No se lee.
            'occurred_at' => '2000-01-01T00:00:00.000000Z',
            'servidorUtc' => '2000-01-01T00:00:00.000000Z',
            'ahora' => '2000-01-01T00:00:00.000000Z',
            'shift_date' => '2000-01-01',
        ]);

        self::assertSame(303, $response->status);

        $row = $this->database->pdo()->query(
            'SELECT canonical,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    to_char(shift_date, \'YYYY-MM-DD\') AS shift_date,
                    abs(extract(epoch FROM now() - occurred_at)) AS apart
               FROM punch'
        )->fetch();
        self::assertIsArray($row);

        $occurred = new DateTimeImmutable((string) $row['occurred_at']);
        self::assertSame('2026', $occurred->format('Y'), 'la marca no puede ser del año que dijo el formulario');
        self::assertLessThan(120, (float) $row['apart'], 'la hora es la del servidor, no la del envío');

        /** @var array<string, mixed> $document */
        $document = json_decode((string) $row['canonical'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($row['occurred_at'], $document['occurred_at'], 'lo hasheado y lo guardado es el mismo instante');
        self::assertNotSame('2000-01-01', $row['shift_date'], 'el día de trabajo tampoco viene del formulario');
        self::assertSame(
            $occurred->setTimezone(new DateTimeZone('America/Monterrey'))->format('Y-m-d'),
            $row['shift_date'],
            'el día es el del calendario del centro',
        );
    }

    public function testTheFicharPageOffersTheFormsAndConfirmsTheMark(): void
    {
        $cookie = $this->login();

        $page = $this->get('/fichar', $cookie);
        self::assertSame(200, $page->status);
        self::assertMatchesRegularExpression('/name="_csrf" value="[0-9a-f]{64}"/', $page->body);
        self::assertMatchesRegularExpression('/name="_idem" value="[0-9a-f-]{36}"/', $page->body);
        self::assertStringContainsString('action="/fichar"', $page->body);
        self::assertStringContainsString('Fichar entrada', $page->body);

        $csrf = $this->csrfOf($page->body);
        $posted = $this->post($cookie, ['_csrf' => $csrf, '_idem' => 'idem-pagina', 'tipo' => 'entrada']);

        preg_match('/marca=([0-9a-f-]{36})/', (string) $posted->headers['Location'], $matches);
        $confirmation = $this->app()->handle(new Request('GET', '/fichar', [
            'marca' => $matches[1],
        ], [], ['oci_sesion' => $cookie]));
        self::assertSame(200, $confirmation->status);
        self::assertStringContainsString('Marca registrada', $confirmation->body);
        // La constancia se nombra por lo que hay: sin PSC contratado, no hay sello.
        self::assertStringContainsString('en cola de sellado', $confirmation->body);
        self::assertStringNotContainsString('sellada', $confirmation->body);
    }

    public function testWithoutAnActiveSiteTheRefusalExplainsItself(): void
    {
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);
        (new Staff($this->database->pdo()))->setSiteActive('MTY-01', false);

        $response = $this->post($cookie, ['_csrf' => $csrf, '_idem' => 'idem-sin-centro', 'tipo' => 'entrada']);

        self::assertSame(303, $response->status);
        self::assertSame('/fichar?error=centro', $response->headers['Location']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testTheStateApiIsReadOnly(): void
    {
        self::assertSame(405, $this->app()->handle(new Request('POST', '/api/estado'))->status);
    }

    public function testAnAccountThatDoesNotPunchIsTold(): void
    {
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);
        $cookie = $this->login('admin@ixaya.test');
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);

        $response = $this->post($cookie, ['_csrf' => $csrf, '_idem' => 'idem-admin', 'tipo' => 'entrada']);

        self::assertSame('/fichar?error=sinpersona', $response->headers['Location']);
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    /** Entra y devuelve la cookie de sesión. */
    private function login(string $code = 'EMP-001'): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $cookie = $this->cookieOf($form);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $this->csrfOf($form->body),
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));

        self::assertSame('/panel', $response->headers['Location'], 'la prueba necesita una sesión abierta');

        // Al entrar se estrena token: la cookie que vale es la que devuelve este POST.
        return $this->cookieOf($response);
    }

    /** @param array<string, string> $fields */
    private function post(string $cookie, array $fields): Response
    {
        return $this->app()->handle(new Request('POST', '/fichar', [], $fields, ['oci_sesion' => $cookie]));
    }

    /** @param array<string, string> $query */
    private function get(string $path, string $cookie, array $query = []): Response
    {
        return $this->app()->handle(new Request('GET', $path, $query, [], ['oci_sesion' => $cookie]));
    }

    private function cookieOf(Response $response): string
    {
        $header = $response->headers['Set-Cookie'] ?? '';
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'la respuesta tenía que emitir la cookie de sesión: ' . $header);

        return $matches[1];
    }

    private function csrfOf(string $html): string
    {
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'el formulario tiene que traer su CSRF');

        return $matches[1];
    }

    /** @return array{exit: int, output: string} */
    private function runVerifyChain(): array
    {
        $command = [PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'];

        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_TSA_CAFILE' => TimestampFixture::caFile(),
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-chain');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
