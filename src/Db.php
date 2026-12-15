<?php

declare(strict_types=1);

namespace OpenClockIn;

use PDO;
use RuntimeException;

/**
 * Conexión a PostgreSQL desde DATABASE_URL (o desde las variables libpq si no está).
 *
 * Formato aceptado: postgres://usuario:clave@host:puerto/base?params
 */
final class Db
{
    public static function fromEnv(): PDO
    {
        $url = getenv('DATABASE_URL');
        if ($url === false || trim($url) === '') {
            return self::connect(null, null, null, null, null);
        }

        return self::fromUrl($url);
    }

    /**
     * Conecta con una URL concreta, sin pasar por `DATABASE_URL`: es lo que necesita el
     * reinicio del demo, que se conecta con el rol dueño del esquema mientras la
     * aplicación sigue usando el suyo.
     */
    public static function fromUrl(string $url): PDO
    {
        $parts = parse_url($url);
        if ($parts === false || ! isset($parts['scheme'])) {
            throw new RuntimeException('DATABASE_URL no es una URL válida');
        }
        if (! in_array($parts['scheme'], ['postgres', 'postgresql', 'pgsql'], true)) {
            throw new RuntimeException('DATABASE_URL debe ser postgres://, no ' . $parts['scheme']);
        }

        $query = [];
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }

        return self::connect(
            $parts['host'] ?? null,
            isset($parts['port']) ? (int) $parts['port'] : null,
            isset($parts['user']) ? rawurldecode($parts['user']) : null,
            isset($parts['pass']) ? rawurldecode($parts['pass']) : null,
            ltrim($parts['path'] ?? '', '/') ?: null,
            isset($query['sslmode']) ? (string) $query['sslmode'] : null,
        );
    }

    public static function connect(
        ?string $host,
        ?int $port,
        ?string $user,
        ?string $password,
        ?string $database,
        ?string $sslmode = null,
    ): PDO {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $host ?? (getenv('PGHOST') ?: '127.0.0.1'),
            $port ?? (int) (getenv('PGPORT') ?: 5432),
            $database ?? (getenv('PGDATABASE') ?: 'postgres'),
        );
        if ($sslmode !== null) {
            $dsn .= ';sslmode=' . $sslmode;
        }

        $pdo = new PDO(
            $dsn,
            $user ?? (getenv('PGUSER') ?: null),
            $password ?? (getenv('PGPASSWORD') ?: null),
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ],
        );
        // Todos los instantes se leen y se escriben en UTC, sin conversiones ocultas.
        $pdo->exec("SET TIME ZONE 'UTC'");
        $pdo->exec("SET client_encoding TO 'UTF8'");

        return $pdo;
    }
}
