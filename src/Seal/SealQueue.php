<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Ledger;
use OpenClockIn\SealRecord;
use PDO;
use PDOException;
use Throwable;

/**
 * La cola de sellado: qué marca falta por sellar, cuántos intentos lleva y cuándo toca.
 *
 * Cuatro reglas, y cada una tiene su razón medida:
 *
 *  1. **El trabajo nace con la marca, en su misma transacción.** Si se creara después, un
 *     fallo entre las dos cosas dejaría una marca sin constancia y sin nadie que se
 *     acordara de sellarla. `Ledger::appendPunch()` llama a `schedule()` dentro del INSERT.
 *  2. **Reclamar es atómico y exclusivo.** `FOR UPDATE SKIP LOCKED` en un solo UPDATE: dos
 *     workers nunca se llevan el mismo trabajo, y el que llega tarde no espera, se lleva
 *     otro. El estado pasa a `sent` con `next_attempt_at` como alquiler, así que un proceso
 *     que muere a mitad libera la fila sola cuando caduca, sin revisor de muertos.
 *  3. **Reintentar tiene ritmo.** 1 s, 5 s, 30 s, 5 min, 30 min y ahí se queda: una marca
 *     sin sello no caduca, así que el producto no abandona — pasado el tope de intentos
 *     avisa (`--status`, y el worker lo dice) y sigue intentándolo cada media hora. Lo que
 *     sí se abandona es lo que no se arregla reintentando: eso se marca `permanent` y sale
 *     en la lista de revisión humana.
 *  4. **Sellar dos veces no es un error.** El token se pide, se recibe y se guarda; si el
 *     proceso muere entre recibirlo y guardarlo, el reintento pide otro y la `UNIQUE
 *     seal_one_per_punch` decide. Un choque ahí es el cinturón haciendo su trabajo, no un
 *     fallo: el trabajo se da por sellado y la evidencia que queda es la primera que entró.
 */
final class SealQueue
{
    /** Espera antes del siguiente intento, por número de intento. La última se repite. */
    public const BACKOFF_SECONDS = [1, 5, 30, 300, 1800];

    public function __construct(
        private readonly PDO $pdo,
        private readonly int $maxAttempts = 5,
        private readonly int $leaseSeconds = 120,
        private readonly int $batch = 20,
    ) {
    }

    public static function fromEnvironment(PDO $pdo): self
    {
        $maxAttempts = (int) (getenv('OPENCLOCKIN_SEAL_MAX_ATTEMPTS') ?: 5);
        $batch = (int) (getenv('OPENCLOCKIN_SEAL_BATCH') ?: 20);
        $lease = (int) (getenv('OPENCLOCKIN_SEAL_LEASE') ?: 120);

        return new self(
            $pdo,
            $maxAttempts > 0 ? $maxAttempts : 5,
            $lease > 0 ? $lease : 120,
            $batch > 0 ? $batch : 20,
        );
    }

    /**
     * Encola una marca recién creada. Idempotente: si ya tenía trabajo, no pasa nada.
     *
     * Se llama dentro de la transacción de `Ledger::appendPunch()` a propósito.
     */
    public static function schedule(PDO $pdo, string $punchUid): void
    {
        $pdo->prepare(
            'INSERT INTO seal_job (punch_uid) VALUES (:punch) ON CONFLICT (punch_uid) DO NOTHING'
        )->execute([':punch' => $punchUid]);
    }

    public function maxAttempts(): int
    {
        return $this->maxAttempts;
    }

    /**
     * Reclama hasta `$limit` trabajos que ya tocan. Es una sola sentencia: el `UPDATE` y el
     * `SELECT ... FOR UPDATE SKIP LOCKED` van juntos, así que no hay hueco entre mirar y
     * marcar en el que se cuele otro worker.
     *
     * @return list<array{uid: string, punch_uid: string, attempts: int}>
     */
    public function claim(?int $limit = null): array
    {
        $limit = $limit ?? $this->batch;

        $statement = $this->pdo->prepare(
            'WITH due AS (
                 SELECT uid
                   FROM seal_job
                  WHERE state <> \'sealed\'
                    AND NOT permanent
                    AND next_attempt_at <= now()
                  ORDER BY next_attempt_at, created_at
                  FOR UPDATE SKIP LOCKED
                  LIMIT :limite
             )
             UPDATE seal_job j
                SET state = \'sent\',
                    attempts = j.attempts + 1,
                    last_attempt_at = now(),
                    next_attempt_at = now() + make_interval(secs => :alquiler)
               FROM due
              WHERE j.uid = due.uid
          RETURNING j.uid, j.punch_uid, j.attempts'
        );
        $statement->bindValue(':limite', $limit, PDO::PARAM_INT);
        $statement->bindValue(':alquiler', $this->leaseSeconds, PDO::PARAM_INT);
        $statement->execute();

        $jobs = [];
        foreach ($statement->fetchAll() as $row) {
            $jobs[] = [
                'uid' => (string) $row['uid'],
                'punch_uid' => (string) $row['punch_uid'],
                'attempts' => (int) $row['attempts'],
            ];
        }

        return $jobs;
    }

    /**
     * Guarda el sello y da el trabajo por terminado, en una transacción.
     *
     * Si la marca ya tenía sello (UNIQUE `seal_one_per_punch`) no se toca la constancia que
     * existe: el trabajo se cierra igual, que es lo correcto cuando el proceso murió entre
     * recibir el token y guardarlo.
     */
    public function markSealed(string $jobUid, SealRecord $seal): void
    {
        $this->pdo->beginTransaction();
        try {
            (new Ledger($this->pdo))->recordSeal($seal);
            $this->close($jobUid);
            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            if ($e->getCode() !== '23505') {
                throw $e;
            }

            // Conflicto esperado: otra pasada (o este mismo proceso antes de morir) ya guardó
            // una constancia para esta marca. La cola no puede quedar pendiente por eso.
            $this->pdo->beginTransaction();
            try {
                $this->close($jobUid);
                $this->pdo->commit();
            } catch (Throwable $fallback) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $fallback;
            }
        }
    }

    /**
     * Guarda la constancia sin cerrar el trabajo.
     *
     * Hace falta desde que una marca puede tener varias pruebas: con un PSC y un anclaje, la
     * constancia del PSC se guarda en cuanto llega y el trabajo se cierra cuando están todas. El
     * choque con `seal_one_per_punch` es esperado (reintento tras un proceso que murió entre
     * recibir el token y guardarlo) y se traga: la evidencia que queda es la primera que entró.
     */
    public function recordSeal(SealRecord $seal): void
    {
        try {
            (new Ledger($this->pdo))->recordSeal($seal);
        } catch (PDOException $e) {
            if ($e->getCode() !== '23505') {
                throw $e;
            }
        }
    }

    /** Da el trabajo por terminado sin guardar nada más (sus pruebas ya están guardadas). */
    public function closeThrough(string $jobUid): void
    {
        $this->close($jobUid);
    }

    public function markFailed(string $jobUid, int $attempts, string $error, bool $permanent = false): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE seal_job
                SET state = \'failed\',
                    last_error = :error,
                    permanent = :permanente,
                    next_attempt_at = now() + make_interval(secs => :espera)
              WHERE uid = :uid'
        );
        $statement->bindValue(':error', self::shorten($error));
        $statement->bindValue(':permanente', $permanent, PDO::PARAM_BOOL);
        $statement->bindValue(':espera', self::backoffFor($attempts), PDO::PARAM_INT);
        $statement->bindValue(':uid', $jobUid);
        $statement->execute();
    }

    /** Segundos de espera tras el intento número `$attempts` (1 = primer fallo). */
    public static function backoffFor(int $attempts): int
    {
        $index = min(max($attempts, 1), count(self::BACKOFF_SECONDS)) - 1;

        return self::BACKOFF_SECONDS[$index];
    }

    public function hasReachedCap(int $attempts): bool
    {
        return $attempts >= $this->maxAttempts;
    }

    /**
     * Lo que se mira cuando algo huele raro: cuántos faltan, qué edad tiene el más viejo,
     * qué está esperando a una persona y cuáles fueron los últimos errores.
     *
     * @return array{
     *     waiting: int, in_flight: int, failed: int, review: int, sealed: int,
     *     over_cap: int, orphans: int,
     *     oldest_pending_age_seconds: int|null, oldest_pending_occurred_at: string|null,
     *     last_errors: list<array{punch_uid: string, attempts: int, error: string, next_attempt_at: string}>
     * }
     */
    public function status(): array
    {
        $counts = $this->pdo->prepare(
            'SELECT count(*) FILTER (WHERE state <> \'sealed\' AND NOT permanent) AS waiting,
                    count(*) FILTER (WHERE state = \'sent\') AS in_flight,
                    count(*) FILTER (WHERE state = \'failed\' AND NOT permanent) AS failed,
                    count(*) FILTER (WHERE permanent) AS review,
                    count(*) FILTER (WHERE state = \'sealed\') AS sealed,
                    count(*) FILTER (WHERE state <> \'sealed\' AND NOT permanent AND attempts >= :tope) AS over_cap
               FROM seal_job'
        );
        $counts->bindValue(':tope', $this->maxAttempts, PDO::PARAM_INT);
        $counts->execute();
        /** @var array<string, string> $row */
        $row = $counts->fetch();

        $oldest = $this->pdo->query(
            'SELECT to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    extract(epoch FROM now() - p.occurred_at)::bigint AS age_seconds
               FROM seal_job j
               JOIN punch p ON p.uid = j.punch_uid
              WHERE j.state <> \'sealed\' AND NOT j.permanent
              ORDER BY p.occurred_at
              LIMIT 1'
        )->fetch();

        $errors = $this->pdo->query(
            'SELECT punch_uid, attempts, coalesce(last_error, \'\') AS last_error,
                    to_char(next_attempt_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS next_attempt_at
               FROM seal_job
              WHERE state = \'failed\'
              ORDER BY last_attempt_at DESC NULLS LAST
              LIMIT 5'
        )->fetchAll();

        return [
            'waiting' => (int) $row['waiting'],
            'in_flight' => (int) $row['in_flight'],
            'failed' => (int) $row['failed'],
            'review' => (int) $row['review'],
            'sealed' => (int) $row['sealed'],
            'over_cap' => (int) $row['over_cap'],
            'orphans' => $this->orphans(),
            'oldest_pending_age_seconds' => $oldest === false ? null : (int) $oldest['age_seconds'],
            'oldest_pending_occurred_at' => $oldest === false ? null : (string) $oldest['occurred_at'],
            'last_errors' => array_map(
                static fn (array $error): array => [
                    'punch_uid' => (string) $error['punch_uid'],
                    'attempts' => (int) $error['attempts'],
                    'error' => (string) $error['last_error'],
                    'next_attempt_at' => (string) $error['next_attempt_at'],
                ],
                $errors,
            ),
        ];
    }

    /**
     * Lo que publica `/salud`: cuánto falta por sellar y cuándo fue el último sello bueno.
     *
     * Dos consultas de agregado y nada más: el diagnóstico se pide desde un healthcheck que
     * corre cada pocos segundos, así que aquí no se recorre la cola ni se habla con el PSC.
     *
     * @return array{pending: int, review: int, last_sealed_at: string|null}
     */
    public function summary(): array
    {
        $row = $this->pdo->query(
            'SELECT count(*) FILTER (WHERE state <> \'sealed\' AND NOT permanent) AS pending,
                    count(*) FILTER (WHERE permanent) AS review,
                    to_char(max(sealed_at) AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS last_sealed_at
               FROM seal_job'
        )->fetch();
        /** @var array<string, string|null>|false $row */
        $row = $row === false ? [] : $row;

        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'review' => (int) ($row['review'] ?? 0),
            'last_sealed_at' => isset($row['last_sealed_at']) ? (string) $row['last_sealed_at'] : null,
        ];
    }

    /**
     * Marcas sin constancia y sin trabajo en cola. Tiene que ser siempre 0: si no lo es, algo
     * creó una marca sin pasar por `Ledger::appendPunch()` y esa marca no se sellaría nunca.
     */
    private function orphans(): int
    {
        return (int) $this->pdo->query(
            'SELECT count(*)
               FROM punch p
              WHERE NOT EXISTS (SELECT 1 FROM seal s WHERE s.punch_uid = p.uid)
                AND NOT EXISTS (SELECT 1 FROM seal_job j WHERE j.punch_uid = p.uid)'
        )->fetchColumn();
    }

    private function close(string $jobUid): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE seal_job
                SET state = \'sealed\', sealed_at = now(), last_error = NULL, next_attempt_at = now()
              WHERE uid = :uid AND state <> \'sealed\''
        );
        $statement->execute([':uid' => $jobUid]);
    }

    private static function shorten(string $error): string
    {
        $single = trim(preg_replace('/\s+/', ' ', $error) ?? $error);

        return strlen($single) > 1000 ? substr($single, 0, 997) . '...' : $single;
    }
}
