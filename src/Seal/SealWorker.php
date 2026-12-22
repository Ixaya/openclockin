<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\SealRecord;
use PDO;
use Throwable;

/**
 * El consumidor de la cola: reclama trabajos vencidos, pide el sello y anota el resultado.
 *
 * No decide nada del producto: no toca la marca (el libro es append-only y la hora de la
 * marca no se revisa aquí), no inventa constancias y no esconde los fallos. Lo único que
 * hace es mover cada marca de «falta el sello» a «ya está» o a «se reintenta tal día».
 *
 * Se puede correr a mano o desde un temporizador: una pasada termina cuando no quedan
 * trabajos vencidos, y lo que no toca todavía se queda esperando su `next_attempt_at`.
 */
final class SealWorker
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly SealingProvider $client,
        private readonly SealQueue $queue,
    ) {
    }

    /**
     * De dónde sale el sello, en este orden:
     *
     *  1. el proveedor **activo** del registro (`sealing_provider`), que es lo que elige el
     *     administrador de la lista y lo que lleva la política, la cadena y la autenticación;
     *  2. si no hay ninguno registrado todavía, la configuración del entorno
     *     (`SealClient::fromEnvironment()`), que es como sellaba la v1.
     *
     * No hay una tercera vía y no se mezclan: en cuanto hay un proveedor activo, la base
     * manda y las variables de entorno del PSC dejan de mirarse.
     */
    public static function fromEnvironment(PDO $pdo): self
    {
        $registry = ProviderRegistry::fromEnvironment($pdo);

        return new self(
            $pdo,
            $registry->activeOrNull() ?? SealClient::fromEnvironment(),
            SealQueue::fromEnvironment($pdo),
        );
    }

    /**
     * Una pasada por la cola.
     *
     * @param int $limit tope de intentos en esta pasada (0 = hasta que no queden vencidos)
     *
     * @return array{sealed: int, failed: int, review: int, attempts: int, warnings: list<string>}
     */
    public function run(int $limit = 0): array
    {
        $report = ['sealed' => 0, 'failed' => 0, 'review' => 0, 'attempts' => 0, 'warnings' => []];

        while ($limit === 0 || $report['attempts'] < $limit) {
            $remaining = $limit === 0 ? null : $limit - $report['attempts'];
            $jobs = $this->queue->claim($remaining);

            if ($jobs === []) {
                break;
            }

            foreach ($jobs as $job) {
                $report['attempts']++;
                $this->process($job, $report);
            }
        }

        return $report;
    }

    /** @param array{uid: string, punch_uid: string, attempts: int} $job @param array{sealed: int, failed: int, review: int, attempts: int, warnings: list<string>} $report */
    private function process(array $job, array &$report): void
    {
        $attempts = $job['attempts'];
        $hash = $this->recordHash($job['punch_uid']);

        if ($hash === null) {
            $this->queue->markFailed($job['uid'], $attempts, 'la marca del trabajo ya no existe', true);
            $report['review']++;
            $report['warnings'][] = sprintf(
                'revisión: el trabajo %s apunta a una marca que no existe (%s)',
                $job['uid'],
                $job['punch_uid'],
            );

            return;
        }

        try {
            $outcome = $this->client->seal($job['punch_uid'], $hash);
        } catch (Throwable $e) {
            // Un fallo inesperado del propio worker no puede perder la marca: vuelve a la cola.
            $outcome = SealOutcome::retry('fallo inesperado del worker: ' . $e->getMessage());
        }

        if ($outcome->isSealed() && $outcome->seal instanceof SealRecord) {
            try {
                $this->queue->markSealed($job['uid'], $outcome->seal);
                $report['sealed']++;

                return;
            } catch (Throwable $e) {
                $outcome = SealOutcome::retry('no se pudo guardar la constancia: ' . $e->getMessage());
            }
        }

        $permanent = $outcome->isReview();
        $this->queue->markFailed($job['uid'], $attempts, $outcome->detail, $permanent);

        if ($permanent) {
            $report['review']++;
            $report['warnings'][] = sprintf(
                'revisión humana: la marca %s necesita que alguien mire esto → %s',
                $job['punch_uid'],
                $outcome->detail,
            );

            return;
        }

        $report['failed']++;

        if ($this->queue->hasReachedCap($attempts)) {
            $report['warnings'][] = sprintf(
                'aviso: la marca %s lleva %d intentos sin sellar (tope %d) y sigue en cola; último error: %s',
                $job['punch_uid'],
                $attempts,
                $this->queue->maxAttempts(),
                $outcome->detail,
            );
        }
    }

    private function recordHash(string $punchUid): ?string
    {
        $statement = $this->pdo->prepare('SELECT encode(record_hash, \'hex\') FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $punchUid]);
        $hash = $statement->fetchColumn();

        return $hash === false ? null : (string) $hash;
    }
}
