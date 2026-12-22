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
 * base vacía, una a una.
 *
 * Orden vigente (las ramas de la v1, ya integradas):
 *   0001 ledger · 0002 append-only · 0003 instante atado al documento (fix de integridad)
 *   0004 acceso y alta · 0005 clave `_idem` del fichaje · 0006 cola de sellado ·
 *   0007 registro de proveedores de sellado y la cadena CA guardada con cada sello ·
 *   0008 anclaje público y nivel por sello · 0009 registro alternativo (bandeja + anotación)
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

        self::assertSame(['0001', '0002', '0003', '0004', '0005', '0006', '0007', '0008', '0009'], $this->database->migrator()->up());
        self::assertSame(
            ['account', 'alternative_event', 'anchor', 'evidence_bundle', 'punch', 'punch_correction', 'punch_idem', 'seal', 'seal_job', 'seal_refresh', 'sealing_provider', 'session', 'shift', 'site', 'worker'],
            $this->tables($pdo),
        );
        self::assertTrue($this->viewExists($pdo, 'punch_status'));

        $status = $this->database->migrator()->status();
        self::assertSame(['0001', '0002', '0003', '0004', '0005', '0006', '0007', '0008', '0009'], array_column($status, 'version'));
        self::assertSame([true, true, true, true, true, true, true, true, true], array_column($status, 'applied'));

        self::assertSame(['0009', '0008', '0007', '0006', '0005', '0004', '0003', '0002', '0001'], $this->database->migrator()->reset());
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

        self::assertSame(['0009'], $this->database->migrator()->down(1));
        self::assertNotContains('alternative_event', $this->tables($this->database->pdo()), 'la bandeja era de la 0009');
        self::assertContains('punch', $this->tables($this->database->pdo()), 'el libro no se toca al revertir la bandeja');

        self::assertSame(['0008'], $this->database->migrator()->down(1));
        self::assertNotContains('anchor', $this->tables($this->database->pdo()), 'la tabla de anclajes era de la 0008');
        self::assertFalse(
            $this->columnExists($this->database->pdo(), 'seal', 'level'),
            'el nivel por sello era de la 0008',
        );
        self::assertFalse(
            $this->columnExists($this->database->pdo(), 'sealing_provider', 'kind'),
            'el tipo de proveedor era de la 0008',
        );
        self::assertContains('sealing_provider', $this->tables($this->database->pdo()), 'el registro de proveedores sigue en pie');

        self::assertSame(['0007'], $this->database->migrator()->down(1));
        self::assertNotContains('sealing_provider', $this->tables($this->database->pdo()), 'el registro era de la 0007');
        self::assertFalse(
            $this->columnExists($this->database->pdo(), 'seal', 'ca_chain_pem'),
            'la cadena por sello era de la 0007',
        );
        self::assertContains('seal', $this->tables($this->database->pdo()), 'las constancias ya emitidas siguen en pie');

        self::assertSame(['0006'], $this->database->migrator()->down(1));
        self::assertNotContains('seal_job', $this->tables($this->database->pdo()), 'la cola era de la 0006');
        self::assertContains('seal', $this->tables($this->database->pdo()), 'las constancias ya emitidas siguen en pie');

        self::assertSame(['0005'], $this->database->migrator()->down(1));
        self::assertNotContains('punch_idem', $this->tables($this->database->pdo()), 'la clave _idem era de la 0005');
        self::assertContains('punch', $this->tables($this->database->pdo()), 'el libro sigue en pie');

        self::assertSame(['0004'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el libro sigue en pie tras revertir sólo la 0004');
        self::assertNotContains('account', $this->tables($this->database->pdo()));
        self::assertFalse($this->columnExists($this->database->pdo(), 'site', 'active'), 'la columna active era de la 0004');

        self::assertSame(['0003'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()), 'el esquema sigue en pie tras revertir sólo la 0003');

        self::assertSame(['0002'], $this->database->migrator()->down(1));
        self::assertNotEmpty($this->tables($this->database->pdo()));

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

        self::assertSame(['0009'], $this->database->migrator()->down(1));
        self::assertSame(['0008'], $this->database->migrator()->down(1));
        self::assertSame(['0007'], $this->database->migrator()->down(1));
        self::assertSame(['0006'], $this->database->migrator()->down(1));
        self::assertSame(['0005'], $this->database->migrator()->down(1));
        self::assertSame(['0004'], $this->database->migrator()->down(1));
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
