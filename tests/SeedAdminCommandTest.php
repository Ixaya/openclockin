<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

/**
 * Criterio de aceptación: `bin/seed-admin` deja el primer administrador y es idempotente.
 *
 * Se ejecuta de verdad, en un proceso aparte y contra una base real: es el comando que se
 * corre en cada instalación, y una prueba en proceso no probaría ni el autoload ni el
 * manejo de la contraseña por entorno.
 */
final class SeedAdminCommandTest extends LedgerTestCase
{
    public function testTheFirstAdministratorIsSeeded(): void
    {
        $result = $this->runCommand(['--code=admin@ixaya.test'], 'clave-de-prueba');

        self::assertSame(0, $result['exit'], 'salida del comando: ' . $result['output']);
        self::assertStringContainsString('administrador creado', $result['output']);

        $pdo = $this->database->pdo();
        $statement = $pdo->query("SELECT role, worker_id, password_hash FROM account WHERE code = 'admin@ixaya.test'");
        $row = $statement->fetch();

        self::assertIsArray($row);
        self::assertSame('admin', $row['role']);
        self::assertNull($row['worker_id'], 'un administrador no tiene que ser una persona que fiche');
        self::assertTrue(password_verify('clave-de-prueba', (string) $row['password_hash']));
    }

    public function testRunningItAgainChangesNothingNotEvenThePassword(): void
    {
        self::assertSame(0, $this->runCommand(['--code=admin@ixaya.test'], 'clave-de-prueba')['exit']);
        $before = $this->hashOf('admin@ixaya.test');

        $second = $this->runCommand(['--code=admin@ixaya.test'], 'otra-clave-distinta');

        self::assertSame(0, $second['exit'], 'idempotente: volver a ejecutarlo no es un error');
        self::assertStringContainsString('ya existe', $second['output']);
        self::assertSame(1, $this->countRows("SELECT count(*) FROM account WHERE code = 'admin@ixaya.test'"));
        self::assertSame($before, $this->hashOf('admin@ixaya.test'), 'la contraseña existente no se reescribe');
        self::assertTrue(password_verify('clave-de-prueba', $before));
    }

    public function testAShortPasswordAbortsWithoutCreatingAnything(): void
    {
        $result = $this->runCommand(['--code=admin'], 'corta');

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('al menos', $result['output']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM account'));
    }

    /** @param list<string> $arguments @return array{exit: int, output: string} */
    private function runCommand(array $arguments, string $password): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__) . '/bin/seed-admin'], $arguments);

        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_ADMIN_PASSWORD' => $password,
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/seed-admin');

        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return ['exit' => $exit, 'output' => (string) $output];
    }

    private function hashOf(string $code): string
    {
        $statement = $this->database->pdo()->prepare('SELECT password_hash FROM account WHERE code = :code');
        $statement->execute([':code' => $code]);

        return (string) $statement->fetchColumn();
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
