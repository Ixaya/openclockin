<?php

declare(strict_types=1);

namespace OpenClockIn;

use PDO;
use Throwable;

/**
 * `GET /salud`: lo que mira el healthcheck del contenedor y la verificación del reinicio
 * diario del demo.
 *
 * Tres condiciones, y las tres se cumplen o el código es 503:
 *
 *  1. **La base contesta.** Si la tabla de migraciones no se puede leer, no hay base.
 *  2. **Las migraciones están al día.** Se comparan las versiones aplicadas con los ficheros
 *     `db/migrations/*.up.sql` del árbol que corre. Una migración pendiente es un esquema
 *     viejo sirviendo código nuevo: el demo no está sano aunque responda.
 *  3. **La semilla está puesta.** El centro del demo existe y hay al menos una persona; sin
 *     ellos el kiosko no tiene a quién ofrecer y el informe sale vacío.
 *
 * No crea la tabla de migraciones (`Migrator::status()` lo hace): este endpoint corre con
 * el rol de la aplicación, que no tiene DDL, y un healthcheck no debe escribir en la base.
 *
 * El cuerpo no lleva ni el mensaje de la excepción ni nombres: es público y va sin sesión.
 */
final class Salud
{
    public const DEMO_SITE_POR_DEFECTO = 'DEMO-01';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $migrationsDirectory,
        private readonly string $demoSite = self::DEMO_SITE_POR_DEFECTO,
    ) {
    }

    /** @return array{status: int, body: array<string, mixed>} */
    public function estado(): array
    {
        try {
            $aplicadas = $this->appliedVersions();
        } catch (Throwable) {
            return self::noSana('base');
        }

        $ultima = $aplicadas === [] ? '' : (string) end($aplicadas);
        if (array_diff($this->versionsOnDisk(), $aplicadas) !== []) {
            return self::noSana('migraciones', ['migraciones' => $ultima]);
        }

        try {
            $trabajadores = (int) $this->pdo->query('SELECT count(*) FROM worker')->fetchColumn();
            $centros = $this->count(
                'SELECT count(*) FROM site WHERE code = :code',
                [':code' => $this->demoSite],
            );
        } catch (Throwable) {
            return self::noSana('base', ['migraciones' => $ultima]);
        }

        if ($trabajadores === 0 || $centros === 0) {
            return self::noSana('semilla', ['migraciones' => $ultima, 'trabajadores' => $trabajadores]);
        }

        return [
            'status' => 200,
            'body' => ['ok' => true, 'migraciones' => $ultima, 'trabajadores' => $trabajadores],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     * @return array{status: int, body: array<string, mixed>}
     */
    private static function noSana(string $motivo, array $extra = []): array
    {
        return ['status' => 503, 'body' => ['ok' => false, 'motivo' => $motivo] + $extra];
    }

    /** @return list<string> */
    private function appliedVersions(): array
    {
        $statement = $this->pdo->query('SELECT version FROM schema_migration ORDER BY version');
        if ($statement === false) {
            throw new \RuntimeException('sin tabla de migraciones');
        }

        $versions = [];
        foreach ($statement->fetchAll() as $row) {
            $versions[] = (string) $row['version'];
        }

        return $versions;
    }

    /** @return list<string> */
    private function versionsOnDisk(): array
    {
        $files = glob($this->migrationsDirectory . '/*.up.sql') ?: [];
        sort($files, SORT_STRING);

        $versions = [];
        foreach ($files as $file) {
            if (preg_match('/(\d{4})_[a-z0-9_]+\.up\.sql$/', $file, $matches) === 1) {
                $versions[] = $matches[1];
            }
        }

        return $versions;
    }

    /** @param array<string, mixed> $parameters */
    private function count(string $sql, array $parameters): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }
}
