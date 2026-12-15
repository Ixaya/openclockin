<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use DateTimeImmutable;
use DateTimeZone;
use OpenClockIn\PunchRecord;
use OpenClockIn\Tests\Support\TestDatabase;
use OpenClockIn\Uuid;
use PHPUnit\Framework\TestCase;

/**
 * Base común: cada test estrena base de datos migrada y sembrada, y la borra al final.
 */
abstract class LedgerTestCase extends TestCase
{
    protected TestDatabase $database;

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = TestDatabase::create(dirname(__DIR__) . '/db/migrations');
        $this->database->migrate()->seed();
    }

    protected function tearDown(): void
    {
        $this->database->drop();
        parent::tearDown();
    }

    protected function instant(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value, new DateTimeZone('UTC'));
    }

    protected function punch(
        string $uid,
        string $occurredAt = '2026-12-13T14:03:07.123456Z',
        string $kind = 'in',
        ?string $supersedesUid = null,
        string $origin = 'web',
        string $workerCode = 'EMP-001',
        string $siteCode = 'MTY-01',
    ): PunchRecord {
        return new PunchRecord(
            $uid,
            $workerCode,
            $siteCode,
            '2026-12-13',
            $kind,
            $this->instant($occurredAt),
            $origin,
            $supersedesUid,
        );
    }

    protected function newUid(): string
    {
        return Uuid::v4();
    }

    /**
     * Ejecuta $operation con los triggers indicados desactivados.
     *
     * Es la única vía realista de atacar el registro con privilegios: `DISABLE TRIGGER` lo
     * puede hacer el dueño de la tabla, y un superusuario siempre. Sirve para demostrar que,
     * incluso por ahí, o la base o `bin/verify-chain` acaban denunciándolo.
     *
     * @param list<string> $triggers
     */
    protected function withTriggersDisabled(string $table, array $triggers, callable $operation): void
    {
        $pdo = $this->database->pdo();

        foreach ($triggers as $trigger) {
            $pdo->exec(sprintf('ALTER TABLE %s DISABLE TRIGGER %s', $table, $trigger));
        }

        try {
            $operation();
        } finally {
            foreach ($triggers as $trigger) {
                $pdo->exec(sprintf('ALTER TABLE %s ENABLE TRIGGER %s', $table, $trigger));
            }
        }
    }
}
