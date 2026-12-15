<?php

declare(strict_types=1);

namespace OpenClockIn\Tests\Support;

use OpenClockIn\Auth;
use OpenClockIn\Db;
use OpenClockIn\Migrator;
use PDO;
use RuntimeException;

/**
 * Base de datos desechable para los tests: se crea vacía, se migra y se borra.
 *
 * No se toca ninguna base existente: cada test estrena nombre (`oc_test_<aleatorio>`).
 */
final class TestDatabase
{
    private ?PDO $connection;

    private function __construct(
        public readonly string $name,
        PDO $connection,
        private readonly PDO $admin,
        private readonly string $migrationsDirectory,
    ) {
        $this->connection = $connection;
    }

    public static function create(string $migrationsDirectory): self
    {
        $admin = Db::fromEnv();
        $name = 'oc_test_' . bin2hex(random_bytes(5));
        $admin->exec(sprintf('CREATE DATABASE %s', self::quoteIdentifier($name)));

        $connection = Db::connect(
            host: getenv('PGHOST') ?: '127.0.0.1',
            port: (int) (getenv('PGPORT') ?: 5432),
            user: getenv('PGUSER') ?: null,
            password: getenv('PGPASSWORD') ?: null,
            database: $name,
        );

        return new self($name, $connection, $admin, $migrationsDirectory);
    }

    public function pdo(): PDO
    {
        if ($this->connection === null) {
            throw new RuntimeException('La base de prueba ' . $this->name . ' ya fue cerrada');
        }

        return $this->connection;
    }

    public function migrate(): self
    {
        (new Migrator($this->pdo(), $this->migrationsDirectory))->up();

        return $this;
    }

    public function migrator(): Migrator
    {
        return new Migrator($this->pdo(), $this->migrationsDirectory);
    }

    /**
     * Las versiones de migración que hay en el árbol de trabajo, en orden.
     *
     * Vive aquí y no escrito a mano en cada prueba porque una versión escrita a mano caduca
     * con la siguiente migración y convierte una prueba en un recordatorio de la fecha en que
     * se escribió: la última versión del árbol es un dato, no una constante.
     *
     * @return list<string>
     */
    public static function versionsOnDisk(string $migrationsDirectory): array
    {
        $files = glob($migrationsDirectory . '/*.up.sql') ?: [];
        sort($files, SORT_STRING);

        $versions = [];
        foreach ($files as $file) {
            if (preg_match('/(\d{4})_[a-z0-9_]+\.up\.sql$/', $file, $matches) === 1) {
                $versions[] = $matches[1];
            }
        }

        return $versions;
    }

    /** La última migración del árbol: la que deja una base recién migrada. */
    public static function latestVersion(string $migrationsDirectory): string
    {
        $versions = self::versionsOnDisk($migrationsDirectory);

        return $versions === [] ? '' : (string) end($versions);
    }

    /** Inserta un trabajador y un centro de trabajo listos para fichar. */
    public function seed(string $workerCode = 'EMP-001', string $siteCode = 'MTY-01'): self
    {
        $statement = $this->pdo()->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)');
        $statement->execute([':code' => $workerCode, ':name' => 'Trabajadora de Prueba']);

        $statement = $this->pdo()->prepare(
            'INSERT INTO site (code, name, timezone) VALUES (:code, :name, :tz)'
        );
        $statement->execute([':code' => $siteCode, ':name' => 'Planta Monterrey', ':tz' => 'America/Monterrey']);

        return $this;
    }

    /**
     * Da cuenta de acceso a un trabajador ya sembrado. El código de acceso, si no se dice,
     * es el del trabajador.
     */
    public function seedAccount(
        string $workerCode = 'EMP-001',
        string $password = 'clave-de-prueba',
        string $role = 'worker',
        ?string $loginCode = null,
    ): self {
        $statement = $this->pdo()->prepare(
            'INSERT INTO account (worker_id, code, role, password_hash)
             SELECT uid, :login, :role, :hash FROM worker WHERE code = :worker'
        );
        $statement->execute([
            ':login' => $loginCode ?? $workerCode,
            ':role' => $role,
            ':hash' => Auth::hash($password),
            ':worker' => $workerCode,
        ]);

        return $this;
    }

    /** Administrador sin persona enlazada: la cuenta que siembra `bin/seed-admin`. */
    public function seedAdmin(string $loginCode = 'admin', string $password = 'clave-de-prueba'): self
    {
        $statement = $this->pdo()->prepare(
            'INSERT INTO account (worker_id, code, role, password_hash) VALUES (NULL, :code, \'admin\', :hash)'
        );
        $statement->execute([':code' => $loginCode, ':hash' => Auth::hash($password)]);

        return $this;
    }

    public function drop(): void
    {
        $this->connection = null;
        $this->admin->exec(
            sprintf('DROP DATABASE IF EXISTS %s WITH (FORCE)', self::quoteIdentifier($this->name))
        );
    }

    private static function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }
}
