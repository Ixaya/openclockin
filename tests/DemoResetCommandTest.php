<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Session;
use OpenClockIn\Tests\Support\TestDatabase;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * Criterio de aceptación: `bin/demo-reset` deja la demo como nueva y se puede repetir.
 *
 * Se comprueba lo que el cron del demo necesita: el reinicio borra lo que escribió el
 * público, aplica las migraciones, siembra, y **después el demo funciona sin que nadie
 * toque nada**: `/salud` 200 y un `POST /fichar` que acaba en la confirmación. También la
 * guarda que impide resetear una base que no sea la del demo, y el cerrojo que impide dos
 * reinicios a la vez.
 */
final class DemoResetCommandTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    public function testTheResetLeavesAMigratedAndSeededDatabase(): void
    {
        // Basura de un día de demo: una marca y una persona que el público pudo crear.
        $this->database->pdo()->exec("INSERT INTO worker (code, full_name) VALUES ('INTRUSO', 'Persona Intrusa')");

        $result = $this->runReset();

        self::assertSame(0, $result['exit'], 'salida del reinicio: ' . $result['output']);
        self::assertStringContainsString('demo reiniciada', $result['output']);

        self::assertSame(
            TestDatabase::versionsOnDisk(dirname(__DIR__) . '/db/migrations'),
            array_column($this->database->migrator()->status(), 'version'),
            'el esquema queda completo tras el DROP',
        );
        self::assertSame(
            array_fill_keys(TestDatabase::versionsOnDisk(dirname(__DIR__) . '/db/migrations'), true),
            array_column($this->database->migrator()->status(), 'applied', 'version'),
        );
        self::assertSame(0, $this->countRows("SELECT count(*) FROM worker WHERE code = 'INTRUSO'"), 'lo del día anterior se fue');
        self::assertSame(6, $this->countRows('SELECT count(*) FROM worker'));
        self::assertSame(720, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(1, $this->countRows("SELECT count(*) FROM site WHERE code = 'DEMO-01'"));
    }

    public function testTheDemoWorksAfterTheResetWithoutTouchingAnything(): void
    {
        self::assertSame(0, $this->runReset()['exit']);

        // 1) La salud, tal como la consulta el healthcheck del contenedor.
        $health = $this->app()->handle(new Request('GET', '/salud'));
        self::assertSame(200, $health->status);
        /** @var array{ok: bool, migraciones: string, trabajadores: int} $body */
        $body = json_decode($health->body, true, 512, JSON_THROW_ON_ERROR);
        self::assertTrue($body['ok']);
        self::assertSame(
            TestDatabase::latestVersion(dirname(__DIR__) . '/db/migrations'),
            $body['migraciones'],
        );
        self::assertSame(6, $body['trabajadores']);

        // 2) Un fichaje nuevo con la sesión de demostración, por la capa HTTP real.
        $cookie = $this->login();
        $csrf = $this->csrfOf($this->get('/fichar', $cookie)->body);
        $posted = $this->app()->handle(new Request('POST', '/fichar', [], [
            '_csrf' => $csrf,
            '_idem' => 'idem-tras-reinicio',
            'tipo' => 'entrada',
        ], [Session::COOKIE_NAME => $cookie]));

        self::assertSame(303, $posted->status);
        self::assertMatchesRegularExpression(
            '#^/fichar\?marca=[0-9a-f-]{36}$#',
            $posted->headers['Location'] ?? '',
            'una marca nueva acaba en su confirmación: ' . ($posted->headers['Location'] ?? ''),
        );

        $confirmation = $this->app()->handle(new Request('GET', '/fichar', [
            'marca' => (string) preg_replace('#^/fichar\?marca=([0-9a-f-]{36})$#', '$1', (string) $posted->headers['Location']),
        ], [], [Session::COOKIE_NAME => $cookie]));
        self::assertSame(200, $confirmation->status);
        self::assertStringContainsString('Marca registrada', $confirmation->body);

        // 3) Y la cadena del libro sigue verificando con esa marca dentro.
        $verified = $this->runVerifyChain();
        self::assertSame(0, $verified['exit'], $verified['output']);
        self::assertStringContainsString('0 fallos', $verified['output']);
    }

    public function testRunningItTwiceIsFine(): void
    {
        self::assertSame(0, $this->runReset()['exit'], 'primer reinicio');

        $second = $this->runReset();

        self::assertSame(0, $second['exit'], 'segundo reinicio: ' . $second['output']);
        self::assertSame(6, $this->countRows('SELECT count(*) FROM worker'));
        self::assertSame(720, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testTheResetRefusesADatabaseThatIsNotTheDemoOne(): void
    {
        self::assertSame(0, $this->runReset()['exit']);

        // Sin OPENCLOCKIN_DEMO_DB la única base permitida es `oc_demo`; esta prueba corre
        // sobre `oc_test_*`, así que el comando tiene que negarse **antes** de borrar nada.
        $result = $this->runReset(['OPENCLOCKIN_DEMO_DB' => '']);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('me niego a resetear', $result['output']);
        self::assertSame(720, $this->countRows('SELECT count(*) FROM punch'), 'la base quedó intacta');
        self::assertSame(6, $this->countRows('SELECT count(*) FROM worker'));
    }

    public function testASecondResetDoesNotStartWhileOneIsRunning(): void
    {
        $lockPath = sys_get_temp_dir() . '/openclockin-demo-reset-test-' . bin2hex(random_bytes(4)) . '.lock';
        $held = fopen($lockPath, 'c');
        self::assertIsResource($held);
        self::assertTrue(flock($held, LOCK_EX | LOCK_NB), 'la prueba necesita el cerrojo en la mano');

        try {
            $result = $this->runReset(['OPENCLOCKIN_DEMO_LOCK' => $lockPath]);

            self::assertSame(3, $result['exit'], 'un segundo reinicio se va sin tocar la base: ' . $result['output']);
            self::assertStringContainsString('ya hay un reinicio', $result['output']);
            self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'), 'no borró nada');
        } finally {
            flock($held, LOCK_UN);
            fclose($held);
            @unlink($lockPath);
        }
    }

    public function testTheResetWithoutItsConnectionStringFailsLoudly(): void
    {
        $result = $this->runReset(['OPENCLOCKIN_DEMO_RESET_URL' => '']);

        self::assertSame(2, $result['exit'], 'el cron tiene que ver un código distinto de 0');
        self::assertStringContainsString('OPENCLOCKIN_DEMO_RESET_URL', $result['output']);
    }

    private function app(): App
    {
        return new App($this->database->pdo(), dirname(__DIR__) . '/db/migrations');
    }

    /**
     * @param array<string, string> $extra
     * @return array{exit: int, output: string}
     */
    private function runReset(array $extra = []): array
    {
        $environment = array_filter($extra + [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_DEMO_RESET_URL' => $this->url(),
            'OPENCLOCKIN_DEMO_DB' => $this->database->name,
            'OPENCLOCKIN_DEMO_PASSWORD' => self::PASSWORD,
            'OPENCLOCKIN_DEMO_LOCK' => $this->lockPath(),
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/bin/demo-reset'],
            $descriptors,
            $pipes,
            dirname(__DIR__),
            $environment,
        );
        self::assertIsResource($process, 'no se pudo lanzar bin/demo-reset');

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /** La cadena de conexión del rol de prueba, en el formato que acepta `Db::fromUrl()`. */
    private function url(): string
    {
        $user = rawurlencode((string) (getenv('PGUSER') ?: 'postgres'));
        $password = (string) getenv('PGPASSWORD');
        $credentials = $password === '' ? $user : $user . ':' . rawurlencode($password);

        return sprintf(
            'postgres://%s@%s:%d/%s',
            $credentials,
            getenv('PGHOST') ?: '127.0.0.1',
            (int) (getenv('PGPORT') ?: 5432),
            $this->database->name,
        );
    }

    private function lockPath(): string
    {
        return sys_get_temp_dir() . '/openclockin-demo-reset-test-' . bin2hex(random_bytes(4)) . '.lock';
    }

    /** Entra como una de las personas del demo, con la contraseña que siembra la semilla. */
    private function login(string $code = 'EMP-001'): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $form->headers['Set-Cookie'] ?? '', $cookieMatches);
        $cookie = $cookieMatches[1] ?? '';
        self::assertNotEmpty($cookie, 'el formulario de entrada tenía que emitir cookie');

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $this->csrfOf($form->body),
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], [Session::COOKIE_NAME => $cookie]));

        self::assertSame('/panel', $response->headers['Location'] ?? '', 'la prueba necesita una sesión abierta');

        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $response->headers['Set-Cookie'] ?? '', $matches);
        self::assertNotEmpty($matches[1] ?? '', 'al entrar se estrena token de sesión');

        return $matches[1];
    }

    /** @param array<string, string> $query */
    private function get(string $path, string $cookie, array $query = []): \OpenClockIn\Http\Response
    {
        return $this->app()->handle(new Request('GET', $path, $query, [], [Session::COOKIE_NAME => $cookie]));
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
        $process = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'], $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-chain');

        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
