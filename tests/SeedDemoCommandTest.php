<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Tests\Support\TestDatabase;
use OpenClockIn\Tests\Support\TimestampFixture;
use PHPUnit\Framework\TestCase;

/**
 * Criterio de aceptación: `bin/seed-demo` siembra el demo y es idempotente.
 *
 * Se ejecuta de verdad, en un proceso aparte y contra una base real: la semilla es lo que
 * corre el reinicio diario, y una prueba en proceso no probaría ni el autoload ni el
 * camino de escritura del libro (`Ledger::appendPunch()`).
 *
 * La base se estrena **vacía y migrada**, que es el estado en el que la deja el reinicio:
 * así la prueba ve lo que ve el cron, sin personas sembradas de antemano que tapen un
 * nombre mal puesto.
 *
 * La segunda vuelta no puede añadir ni una fila: si añadiera, el reinicio diario del demo
 * iría acumulando datos hasta que la base del contenedor no cupiera.
 */
final class SeedDemoCommandTest extends TestCase
{
    private const PASSWORD = 'clave-de-prueba';

    private const WORKERS = 6;
    private const DAYS = 30;
    private const PER_DAY = 4;

    /** El día en curso: una persona en turno y dos con la jornada cerrada. */
    private const HOY = 7;

    private TestDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = TestDatabase::create(dirname(__DIR__) . '/db/migrations');
        $this->database->migrate();
    }

    protected function tearDown(): void
    {
        $this->database->drop();
        parent::tearDown();
    }

    public function testTheSeedLeavesTheDemoReady(): void
    {
        $result = $this->runSeed();

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('centro DEMO-01', $result['output']);

        $site = $this->row("SELECT code, name, timezone FROM site WHERE code = 'DEMO-01'");
        self::assertSame('Centro Sintético DEMO-01', $site['name']);
        self::assertSame('America/Mexico_City', $site['timezone']);

        self::assertSame(
            ['Trabajadora de Prueba 01', 'Trabajadora de Prueba 02', 'Trabajadora de Prueba 03',
             'Trabajadora de Prueba 04', 'Trabajadora de Prueba 05', 'Trabajadora de Prueba 06'],
            array_column($this->rows("SELECT full_name FROM worker WHERE code LIKE 'EMP-0%' ORDER BY code"), 'full_name'),
            'nombres evidentemente de prueba, nada de personas verosímiles',
        );

        self::assertSame(
            self::WORKERS * self::DAYS * self::PER_DAY + self::HOY,
            $this->countRows("SELECT count(*) FROM punch WHERE site_id = (SELECT uid FROM site WHERE code = 'DEMO-01')"),
        );

        // Cuatro marcas por día y persona, del día anterior hacia atrás.
        self::assertSame(
            [self::DAYS, self::PER_DAY],
            array_map('intval', array_values((array) $this->row(
                'SELECT count(DISTINCT shift_date) AS dias, count(DISTINCT kind) AS tipos
                   FROM punch
                  WHERE shift_date < (SELECT (now() AT TIME ZONE \'America/Mexico_City\')::date)'
            ))),
        );
        self::assertSame(
            ['in', 'meal_end', 'meal_start', 'out'],
            array_column($this->rows('SELECT DISTINCT kind FROM punch ORDER BY kind'), 'kind'),
        );

        $verified = $this->runVerifyChain();
        self::assertSame(0, $verified['exit'], 'la cadena de la semilla no verifica: ' . $verified['output']);
        self::assertStringContainsString('0 fallos', $verified['output']);
    }

    /**
     * Criterio del demo: quien entre al panel tiene que ver algo. La semilla deja el día en
     * curso con una persona en turno (entrada sin salida) y dos con la jornada cerrada, y
     * todas las marcas de hoy dentro del día local del centro y en el pasado: una marca con
     * hora del futuro no es una marca.
     */
    public function testTheSeedLeavesTheCurrentDayAlive(): void
    {
        self::assertSame(0, $this->runSeed()['exit']);

        $hoy = "(SELECT (now() AT TIME ZONE 'America/Mexico_City')::date)";

        self::assertSame(self::HOY, $this->countRows("SELECT count(*) FROM punch WHERE shift_date = {$hoy}"));
        self::assertSame(
            3,
            $this->countRows(
                "SELECT count(DISTINCT worker_id) FROM punch WHERE shift_date = {$hoy}",
            ),
            'tres personas con marcas de hoy: una en turno y dos con la jornada cerrada',
        );

        // «En turno» es lo que dice el producto: la última marca del día es una entrada.
        self::assertSame(
            1,
            $this->countRows(
                "SELECT count(*) FROM (
                     SELECT DISTINCT ON (p.worker_id) p.kind
                       FROM punch p
                      WHERE p.shift_date = {$hoy} AND p.supersedes_uid IS NULL
                      ORDER BY p.worker_id, p.occurred_at DESC, p.uid DESC
                 ) AS ultima WHERE ultima.kind = 'in'",
            ),
            'una sola persona en turno',
        );

        self::assertSame(
            0,
            $this->countRows(
                "SELECT count(*) FROM punch WHERE shift_date = {$hoy} AND occurred_at > now()",
            ),
            'ninguna marca de hoy puede estar en el futuro',
        );

        // Y el día de trabajo es el día local del instante de la marca, que es lo que exige
        // el documento canónico (0002/0003): si no coincidiera, el INSERT habría fallado.
        self::assertSame(
            0,
            $this->countRows(
                "SELECT count(*) FROM punch
                  WHERE shift_date <> (occurred_at AT TIME ZONE 'America/Mexico_City')::date",
            ),
        );

        $verified = $this->runVerifyChain();
        self::assertSame(0, $verified['exit'], 'el día en curso no verifica: ' . $verified['output']);
    }

    public function testTheDemoAccountsEnterWithTheDocumentedPassword(): void
    {
        self::assertSame(0, $this->runSeed()['exit']);

        self::assertSame(self::WORKERS + 1, $this->countRows('SELECT count(*) FROM account'));
        self::assertSame(
            ['admin' => 1, 'worker' => self::WORKERS],
            $this->rolesByRole(),
        );

        $hashes = array_column($this->rows('SELECT code, password_hash FROM account ORDER BY code'), 'password_hash', 'code');
        self::assertTrue(password_verify(self::PASSWORD, (string) $hashes['EMP-001']));
        self::assertTrue(password_verify(self::PASSWORD, (string) $hashes['admin-demo']));

        $row = $this->row("SELECT worker_id FROM account WHERE code = 'admin-demo'");
        self::assertIsArray($row);
        self::assertNull($row['worker_id'], 'el administrador del demo no es una persona que fiche');
    }

    public function testRunningItTwiceDoesNotAddASingleRow(): void
    {
        $first = $this->runSeed();
        self::assertSame(0, $first['exit'], $first['output']);

        $before = [
            'punch' => $this->countRows('SELECT count(*) FROM punch'),
            'worker' => $this->countRows('SELECT count(*) FROM worker'),
            'site' => $this->countRows('SELECT count(*) FROM site'),
            'account' => $this->countRows('SELECT count(*) FROM account'),
        ];
        $hashes = array_column($this->rows('SELECT uid, encode(record_hash, \'hex\') AS hash FROM punch ORDER BY uid'), 'hash', 'uid');

        $second = $this->runSeed();

        self::assertSame(0, $second['exit'], 'idempotente: volver a sembrar no es un error: ' . $second['output']);
        self::assertStringContainsString('0 marcas nuevas', $second['output']);
        self::assertSame($before, [
            'punch' => $this->countRows('SELECT count(*) FROM punch'),
            'worker' => $this->countRows('SELECT count(*) FROM worker'),
            'site' => $this->countRows('SELECT count(*) FROM site'),
            'account' => $this->countRows('SELECT count(*) FROM account'),
        ]);
        self::assertSame(
            $hashes,
            array_column($this->rows('SELECT uid, encode(record_hash, \'hex\') AS hash FROM punch ORDER BY uid'), 'hash', 'uid'),
            'las marcas ya escritas no se tocan ni se reescriben',
        );
    }

    public function testTheSeedCarriesNoEmailsAndNoPhones(): void
    {
        self::assertSame(0, $this->runSeed()['exit']);

        // Sólo los campos que la semilla escribe: los hashes y los sellos de tiempo no
        // cuentan como texto de una persona.
        $text = '';
        foreach ($this->rows('SELECT code, full_name FROM worker ORDER BY code') as $row) {
            $text .= $row['code'] . ' ' . $row['full_name'] . "\n";
        }
        foreach ($this->rows('SELECT code, name FROM site ORDER BY code') as $row) {
            $text .= $row['code'] . ' ' . $row['name'] . "\n";
        }
        foreach ($this->rows('SELECT code FROM account ORDER BY code') as $row) {
            $text .= $row['code'] . "\n";
        }

        self::assertSame(0, preg_match('/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/i', $text), 'sin correos');
        self::assertSame(0, preg_match('/\+?[0-9][0-9 ()-]{8,}/', $text), 'sin teléfonos');
        self::assertStringContainsString('Trabajadora de Prueba 01', $text, 'el texto revisado es el de la semilla');
    }

    /** @return array{exit: int, output: string} */
    private function runSeed(array $arguments = []): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/seed-demo'], $arguments);

        return $this->runCommand($command);
    }

    /** @return array{exit: int, output: string} */
    private function runVerifyChain(): array
    {
        return $this->runCommand(
            [PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'],
            ['OPENCLOCKIN_TSA_CAFILE' => TimestampFixture::caFile(), 'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl'],
        );
    }

    /** @param list<string> $command @param array<string, string> $extra @return array{exit: int, output: string} */
    private function runCommand(array $command, array $extra = []): array
    {
        $environment = array_filter($extra + [
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_DEMO_PASSWORD' => self::PASSWORD,
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar ' . implode(' ', $command));

        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]) . (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => $output];
    }

    /** @return array<string, string>|null */
    private function row(string $sql): ?array
    {
        $row = $this->database->pdo()->query($sql)->fetch();

        return $row === false ? null : $row;
    }

    /** @return list<array<string, string>> */
    private function rows(string $sql): array
    {
        return $this->database->pdo()->query($sql)->fetchAll();
    }

    /** @return array<string, int> */
    private function rolesByRole(): array
    {
        $counts = ['admin' => 0, 'worker' => 0];
        foreach ($this->rows('SELECT role, count(*) AS n FROM account GROUP BY role') as $row) {
            $counts[$row['role']] = (int) $row['n'];
        }

        return $counts;
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
