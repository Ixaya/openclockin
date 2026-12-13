<?php

declare(strict_types=1);

namespace OpenClockIn;

use PDO;
use RuntimeException;

/**
 * Migraciones en SQL plano: `NNNN_nombre.up.sql` y `NNNN_nombre.down.sql`.
 *
 * Cada migración corre dentro de una transacción y queda registrada con el hash del
 * fichero aplicado; si alguien edita una migración ya aplicada, `status` lo denuncia.
 */
final class Migrator
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly string $directory,
    ) {
    }

    /** @return list<array{version: string, name: string, applied: bool, checksum: string}> */
    public function status(): array
    {
        $this->ensureRegistry();
        $applied = $this->appliedVersions();
        $status = [];

        foreach ($this->migrations() as $migration) {
            $status[] = [
                'version' => $migration['version'],
                'name' => $migration['name'],
                'applied' => isset($applied[$migration['version']]),
                'checksum' => hash_file('sha256', $migration['up']) ?: '',
            ];
        }

        return $status;
    }

    /** @return list<string> versiones aplicadas en esta ejecución */
    public function up(): array
    {
        $this->ensureRegistry();
        $applied = $this->appliedVersions();
        $ran = [];

        foreach ($this->migrations() as $migration) {
            if (isset($applied[$migration['version']])) {
                continue;
            }
            $this->run($migration['up'], $migration);
            $statement = $this->pdo->prepare(
                'INSERT INTO schema_migration (version, checksum) VALUES (:version, :checksum)'
            );
            $statement->execute([
                ':version' => $migration['version'],
                ':checksum' => hash_file('sha256', $migration['up']) ?: '',
            ]);
            $ran[] = $migration['version'];
        }

        return $ran;
    }

    /** @return list<string> versiones revertidas, de la más reciente a la más antigua */
    public function down(?int $steps = null): array
    {
        $this->ensureRegistry();
        $applied = $this->appliedVersions();
        $migrations = array_reverse($this->migrations());
        $reverted = [];

        foreach ($migrations as $migration) {
            if (! isset($applied[$migration['version']])) {
                continue;
            }
            if ($steps !== null && count($reverted) >= $steps) {
                break;
            }
            if (! is_file($migration['down'])) {
                throw new RuntimeException(sprintf(
                    'La migración %s no tiene fichero de reversión (%s)',
                    $migration['version'],
                    $migration['down'],
                ));
            }
            $this->run($migration['down'], $migration);
            $statement = $this->pdo->prepare('DELETE FROM schema_migration WHERE version = :version');
            $statement->execute([':version' => $migration['version']]);
            $reverted[] = $migration['version'];
        }

        return $reverted;
    }

    /** @return list<string> */
    public function reset(): array
    {
        return $this->down();
    }

    private function ensureRegistry(): void
    {
        $this->pdo->exec(
            'CREATE TABLE IF NOT EXISTS schema_migration (
                 version    text PRIMARY KEY,
                 applied_at timestamptz NOT NULL DEFAULT now(),
                 checksum   text NOT NULL
             )'
        );
    }

    /** @return array<string, string> version => checksum */
    private function appliedVersions(): array
    {
        $rows = $this->pdo->query('SELECT version, checksum FROM schema_migration')->fetchAll();
        $applied = [];
        foreach ($rows as $row) {
            $applied[(string) $row['version']] = (string) $row['checksum'];
        }

        return $applied;
    }

    /**
     * @param array{version: string, name: string, up: string, down: string} $migration
     */
    private function run(string $file, array $migration): void
    {
        $sql = file_get_contents($file);
        if ($sql === false || trim($sql) === '') {
            throw new RuntimeException('Migración vacía o ilegible: ' . $file);
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec($sql);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw new RuntimeException(
                sprintf('Falló %s (%s): %s', $migration['version'], basename($file), $e->getMessage()),
                0,
                $e,
            );
        }
    }

    /** @return list<array{version: string, name: string, up: string, down: string}> */
    private function migrations(): array
    {
        $files = glob($this->directory . '/*.up.sql') ?: [];
        sort($files, SORT_STRING);
        $migrations = [];

        foreach ($files as $up) {
            if (preg_match('/(\d{4})_([a-z0-9_]+)\.up\.sql$/', $up, $matches) !== 1) {
                throw new RuntimeException('Nombre de migración no válido: ' . basename($up));
            }
            $migrations[] = [
                'version' => $matches[1],
                'name' => $matches[2],
                'up' => $up,
                'down' => str_replace('.up.sql', '.down.sql', $up),
            ];
        }

        return $migrations;
    }
}
