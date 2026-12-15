<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use DateTimeImmutable;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\PunchRecord;
use OpenClockIn\Tests\Support\TestDatabase;
use OpenClockIn\Uuid;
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

        self::assertSame(['0001', '0002', '0003'], $this->database->migrator()->up());
        self::assertSame(
            ['evidence_bundle', 'punch', 'punch_correction', 'seal', 'seal_refresh', 'shift', 'site', 'worker'],
            $this->tables($pdo),
        );
        self::assertTrue($this->viewExists($pdo, 'punch_status'));

        $status = $this->database->migrator()->status();
        self::assertSame(['0001', '0002', '0003'], array_column($status, 'version'));
        self::assertSame([true, true, true], array_column($status, 'applied'));

        self::assertSame(['0003', '0002', '0001'], $this->database->migrator()->reset());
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

        self::assertSame(['0003'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el esquema sigue en pie tras revertir sólo la 0003');

        self::assertSame(['0002'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el esquema sigue en pie tras revertir sólo la 0002');

        self::assertSame(['0001'], $this->database->migrator()->down(1));
        self::assertSame([], $this->tables($this->database->pdo()));
    }

    /**
     * La reversión de la 0003 no es un no-op: al quitarla, la columna y el documento pueden
     * volver a discrepar en el instante, que es exactamente el hueco que la migración cierra.
     */
    public function testRevertingTheThirdMigrationRemovesTheInstantCheck(): void
    {
        $this->database->migrate()->seed();
        $pdo = $this->database->pdo();

        self::assertSame(['0003'], $this->database->migrator()->down(1));

        $uid = Uuid::v4();
        $canonical = (new PunchCanonicalizer())->punch(new PunchRecord(
            $uid,
            'EMP-001',
            'MTY-01',
            '2026-12-13',
            'in',
            new DateTimeImmutable('2026-12-13T14:03:07.123456Z'),
            'web',
        ));

        $statement = $pdo->prepare(
            'INSERT INTO punch (uid, worker_id, site_id, shift_date, kind, occurred_at, origin, canonical, record_hash)
             SELECT :uid, w.uid, s.uid, :shift_date, :kind, :occurred_at, :origin, :canonical, decode(:record_hash, \'hex\')
               FROM worker w, site s WHERE w.code = :worker_code AND s.code = :site_code'
        );
        $statement->execute([
            ':uid' => $uid,
            ':shift_date' => '2026-12-13',
            ':kind' => 'in',
            ':occurred_at' => '2026-12-13 09:00:00',
            ':origin' => 'web',
            ':canonical' => $canonical,
            ':record_hash' => hash('sha256', $canonical),
            ':worker_code' => 'EMP-001',
            ':site_code' => 'MTY-01',
        ]);

        $count = $pdo->prepare('SELECT count(*) FROM punch WHERE uid = :uid');
        $count->execute([':uid' => $uid]);
        self::assertSame(1, (int) $count->fetchColumn(), 'sin la 0003 la fila entra: por eso hizo falta');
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
