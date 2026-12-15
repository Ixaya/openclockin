<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Criterio de aceptación: las migraciones se aplican y se revierten limpias en una
 * base vacía, una a una.
 */
final class MigrationTest extends TestCase
{
    private TestDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = TestDatabase::create(dirname(__DIR__) . '/db/migrations');
    }

    protected function tearDown(): void
    {
        $this->database->drop();
        parent::tearDown();
    }

    public function testEmptyDatabaseGetsTheWholeSchemaAndThenLosesIt(): void
    {
        $pdo = $this->database->pdo();

        self::assertSame([], $this->tables($pdo), 'la base debe estar vacía antes de migrar');

        self::assertSame(['0001', '0002', '0003', '0004'], $this->database->migrator()->up());
        self::assertSame(
            ['account', 'evidence_bundle', 'punch', 'punch_correction', 'punch_idem', 'seal', 'seal_refresh', 'session', 'shift', 'site', 'worker'],
            $this->tables($pdo),
        );
        self::assertTrue($this->viewExists($pdo, 'punch_status'));

        $status = $this->database->migrator()->status();
        self::assertSame(['0001', '0002', '0003', '0004'], array_column($status, 'version'));
        self::assertSame([true, true, true, true], array_column($status, 'applied'));

        self::assertSame(['0004', '0003', '0002', '0001'], $this->database->migrator()->reset());
        self::assertSame([], $this->tables($pdo));
        self::assertFalse($this->viewExists($pdo, 'punch_status'));
        self::assertSame([], $this->functions($pdo), 'las funciones de inmutabilidad también se van');
    }

    public function testUpIsIdempotent(): void
    {
        $this->database->migrate();

        self::assertSame([], $this->database->migrator()->up(), 'una segunda pasada no aplica nada');
    }

    public function testDownGoesOneStepAtATime(): void
    {
        $this->database->migrate();

        self::assertSame(['0004'], $this->database->migrator()->down(1));
        self::assertNotContains('punch_idem', $this->tables($this->database->pdo()), 'la clave _idem era de la 0004');
        self::assertContains('punch', $this->tables($this->database->pdo()), 'el libro sigue en pie');

        self::assertSame(['0003'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el libro sigue en pie tras revertir sólo la 0003');
        self::assertNotContains('account', $this->tables($this->database->pdo()));
        self::assertFalse($this->columnExists($this->database->pdo(), 'site', 'active'), 'la columna active era de la 0003');

        self::assertSame(['0002'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()));

        self::assertSame(['0001'], $this->database->migrator()->down(1));
        self::assertSame([], $this->tables($this->database->pdo()));
    }

    public function testTheAuthTablesCarryTheirConstraints(): void
    {
        $this->database->migrate();
        $pdo = $this->database->pdo();
        $pdo->exec("INSERT INTO worker (code, full_name) VALUES ('EMP-001', 'Trabajadora de Prueba')");

        // Rol fuera de los tres permitidos: la base no lo admite.
        $rejected = false;
        try {
            $pdo->exec("INSERT INTO account (worker_id, code, role, password_hash)
                        SELECT uid, 'X', 'dueño', 'x' FROM worker WHERE code = 'EMP-001'");
        } catch (\PDOException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'el rol sólo puede ser worker, supervisor o admin');

        // Una cuenta de trabajador sin persona enlazada tampoco.
        $rejected = false;
        try {
            $pdo->exec("INSERT INTO account (worker_id, code, role, password_hash) VALUES (NULL, 'Y', 'worker', 'x')");
        } catch (\PDOException) {
            $rejected = true;
        }
        self::assertTrue($rejected, 'un trabajador que ficha tiene que estar enlazado a su fila de worker');
    }

    /** @return list<string> */
    private function tables(PDO $pdo): array
    {
        $statement = $pdo->query(
            "SELECT tablename FROM pg_tables
              WHERE schemaname = 'public' AND tablename <> 'schema_migration'
              ORDER BY tablename"
        );

        return array_map(static fn (array $row): string => (string) $row['tablename'], $statement->fetchAll());
    }

    private function viewExists(PDO $pdo, string $name): bool
    {
        $statement = $pdo->prepare(
            "SELECT count(*) FROM pg_views WHERE schemaname = 'public' AND viewname = :name"
        );
        $statement->execute([':name' => $name]);

        return (int) $statement->fetchColumn() === 1;
    }

    private function columnExists(PDO $pdo, string $table, string $column): bool
    {
        $statement = $pdo->prepare(
            'SELECT count(*) FROM information_schema.columns WHERE table_name = :table AND column_name = :column'
        );
        $statement->execute([':table' => $table, ':column' => $column]);

        return (int) $statement->fetchColumn() === 1;
    }

    /** @return list<string> */
    private function functions(PDO $pdo): array
    {
        $statement = $pdo->query(
            "SELECT proname FROM pg_proc WHERE proname LIKE 'openclockin%' ORDER BY proname"
        );

        return array_map(static fn (array $row): string => (string) $row['proname'], $statement->fetchAll());
    }
}
