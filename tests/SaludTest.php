<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Salud;
use OpenClockIn\Tests\Support\TestDatabase;

/**
 * `GET /salud` y su clase: el healthcheck del contenedor y la verificación del reinicio.
 *
 * Lo que se comprueba aquí es que el 200 signifique algo: sin esquema, con una migración
 * pendiente o sin semilla el código es 503 y el cuerpo dice por qué.
 */
final class SaludTest extends LedgerTestCase
{
    public function testWithoutSchemaTheAnswerIsNotHealthy(): void
    {
        $empty = TestDatabase::create(dirname(__DIR__) . '/db/migrations');

        try {
            $response = (new App($empty->pdo(), dirname(__DIR__) . '/db/migrations'))
                ->handle(new Request('GET', '/salud'));

            self::assertSame(503, $response->status);
            self::assertSame(['ok' => false, 'motivo' => 'base'], $this->bodyOf($response->body));
        } finally {
            $empty->drop();
        }
    }

    public function testWithAPendingMigrationTheAnswerIsNotHealthy(): void
    {
        // La base del test está migrada y sembrada: se revierte la última migración para
        // dejar un esquema viejo sirviendo código nuevo, que es el caso que hay que cazar.
        $this->database->migrator()->down(1);
        $this->seedDemoSite();

        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertSame(503, $response->status);
        self::assertSame(
            ['ok' => false, 'motivo' => 'migraciones', 'migraciones' => $this->penultimaVersion()],
            $this->bodyOf($response->body),
        );
    }

    public function testWithoutTheSeedTheAnswerIsNotHealthy(): void
    {
        // Migrado y con personas, pero sin el centro del demo: la semilla no está puesta.
        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertSame(503, $response->status);
        self::assertSame(
            ['ok' => false, 'motivo' => 'semilla', 'migraciones' => $this->ultimaVersion(), 'trabajadores' => 1],
            $this->bodyOf($response->body),
        );
    }

    public function testWithSchemaMigrationsAndSeedTheAnswerIsHealthy(): void
    {
        $this->seedDemoSite();

        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertSame(200, $response->status);
        self::assertSame(
            ['ok' => true, 'migraciones' => $this->ultimaVersion(), 'trabajadores' => 1],
            $this->bodyOf($response->body),
        );
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? '');
    }

    public function testTheHealthOfTheSeedDoesNotOpenASession(): void
    {
        $this->seedDemoSite();

        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertArrayNotHasKey('Set-Cookie', $response->headers, 'una ruta pública no reparte cookies');
        self::assertSame(0, $this->countRows('SELECT count(*) FROM session'), 'ni abre sesión en la base');
    }

    public function testTheHealthBodyIsAJsonObject(): void
    {
        $this->seedDemoSite();

        $response = $this->app()->handle(new Request('GET', '/salud'));

        self::assertSame('application/json; charset=UTF-8', $response->headers['Content-Type'] ?? '');
        self::assertStringStartsWith('{', $response->body);
        self::assertStringNotContainsString(PHP_VERSION, $response->body, 'el cuerpo no lleva la versión de PHP: es público');
    }

    private function app(): App
    {
        return new App($this->database->pdo(), dirname(__DIR__) . '/db/migrations');
    }

    /** La última migración del árbol: lo que deja una base migrada, sin escribirlo a mano. */
    private function ultimaVersion(): string
    {
        return TestDatabase::latestVersion(dirname(__DIR__) . '/db/migrations');
    }

    /** La que queda al revertir una: el esquema viejo sirviendo código nuevo. */
    private function penultimaVersion(): string
    {
        $versiones = TestDatabase::versionsOnDisk(dirname(__DIR__) . '/db/migrations');
        self::assertGreaterThanOrEqual(2, count($versiones), 'hacen falta dos migraciones para revertir una');

        return $versiones[count($versiones) - 2];
    }

    /** El centro del demo, que es lo que `Salud` busca para dar la semilla por puesta. */
    private function seedDemoSite(): void
    {
        $this->database->pdo()->exec(
            "INSERT INTO site (code, name, timezone)
             VALUES ('" . Salud::DEMO_SITE_POR_DEFECTO . "', 'Centro Sintético DEMO-01', 'America/Mexico_City')"
        );
    }

    /** @return array<string, mixed> */
    private function bodyOf(string $json): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
