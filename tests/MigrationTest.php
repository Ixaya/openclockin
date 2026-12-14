<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Tests\Support\TestDatabase;
use PDO;
use PHPUnit\Framework\TestCase;

/**
 * Criterio de aceptación: las migraciones se aplican y se revierten limpias en una
 * base vacía.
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

        self::assertSame(['0001', '0002'], $this->database->migrator()->up());
        self::assertSame(
            ['evidence_bundle', 'punch', 'punch_correction', 'seal', 'seal_refresh', 'shift', 'site', 'worker'],
            $this->tables($pdo),
        );
        self::assertTrue($this->viewExists($pdo, 'punch_status'));

        $status = $this->database->migrator()->status();
        self::assertSame(['0001', '0002'], array_column($status, 'version'));
        self::assertSame([true, true], array_column($status, 'applied'));

        self::assertSame(['0002', '0001'], $this->database->migrator()->reset());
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

        self::assertSame(['0002'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el esquema sigue en pie tras revertir sólo la 0002');

        self::assertSame(['0001'], $this->database->migrator()->down(1));
        self::assertSame([], $this->tables($this->database->pdo()));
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

    /** @return list<string> */
    private function functions(PDO $pdo): array
    {
        $statement = $pdo->query(
            "SELECT proname FROM pg_proc WHERE proname LIKE 'openclockin%' ORDER BY proname"
        );

        return array_map(static fn (array $row): string => (string) $row['proname'], $statement->fetchAll());
    }
}
