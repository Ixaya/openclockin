<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\Anchor\AnchorProof;
use OpenClockIn\Anchor\AnchorStore;
use OpenClockIn\SealRecord;
use PDO;
use Throwable;

/**
 * El consumidor de la cola: reclama trabajos vencidos, pide las pruebas y anota el resultado.
 *
 * No decide nada del producto: no toca la marca (el libro es append-only y la hora de la marca no
 * se revisa aquí), no inventa constancias y no esconde los fallos. Lo único que hace es mover cada
 * marca de «falta prueba» a «ya la tiene» o a «se reintenta tal día».
 *
 * Desde la pieza del anclaje público una marca puede tener **varias** pruebas de terceros: el
 * token de un PSC y el anclaje en una cadena o en un registro. El trabajo es el mismo —«esta
 * marca necesita sus pruebas»— y se cierra cuando no queda ninguna pendiente. Lo que ya está
 * guardado no se vuelve a pedir: cada pasada mira qué proveedor tiene ya su prueba para esa marca.
 */
final class SealWorker
{
    /** @var list<SealingProvider> */
    private readonly array $witnesses;

    /** @param list<SealingProvider> $witnesses */
    public function __construct(
        private readonly PDO $pdo,
        array $witnesses,
        private readonly SealQueue $queue,
    ) {
        $this->witnesses = array_values($witnesses);
    }

    /**
     * De dónde salen las pruebas, en este orden:
     *
     *  1. los proveedores **activos** del registro (`sealing_provider`): el PSC y los anclajes
     *     que el administrador ha activado. Un anclaje nunca se activa solo;
     *  2. si no hay ninguno registrado todavía, la configuración del entorno
     *     (`SealClient::fromEnvironment()`), que es como sellaba la v1.
     *
     * No hay una tercera vía y no se mezclan: en cuanto hay proveedores activos, la base manda y
     * las variables de entorno del PSC dejan de mirarse.
     */
    public static function fromEnvironment(PDO $pdo): self
    {
        $witnesses = ProviderRegistry::fromEnvironment($pdo)->witnesses();

        if ($witnesses === []) {
            $witnesses = [SealClient::fromEnvironment()];
        }

        return new self($pdo, $witnesses, SealQueue::fromEnvironment($pdo));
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

    /** Las pruebas que ya tiene esta marca, por proveedor, para no volver a pedirlas. */
    public function pendingWitnesses(string $punchUid): array
    {
        $pending = [];

        foreach ($this->witnesses as $witness) {
            if (! $this->hasProof($punchUid, $witness)) {
                $pending[] = $witness;
            }
        }

        return $pending;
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

        $pending = $this->pendingWitnesses($job['punch_uid']);

        if ($pending === []) {
            // Todas las pruebas ya estaban guardadas (un reintento tras morir entre guardar y
            // cerrar el trabajo): se cierra sin volver a molestar a nadie.
            $this->queue->closeThrough($job['uid']);
            $report['sealed']++;

            return;
        }

        $error = null;
        $permanent = false;

        foreach ($pending as $witness) {
            try {
                $outcome = $witness->seal($job['punch_uid'], $hash);
            } catch (Throwable $e) {
                // Un fallo inesperado del propio worker no puede perder la marca: vuelve a la cola.
                $outcome = SealOutcome::retry('fallo inesperado del worker: ' . $e->getMessage());
            }

            if ($outcome->isSealed() && $outcome->seal instanceof SealRecord) {
                try {
                    $this->queue->recordSeal($outcome->seal);
                } catch (Throwable $e) {
                    $error = sprintf('no se pudo guardar la constancia de %s: %s', $witness->code(), $e->getMessage());
                }

                continue;
            }

            if ($outcome->isAnchored() && $outcome->anchor instanceof AnchorProof) {
                $stored = (new AnchorStore($this->pdo))->record($job['punch_uid'], $outcome->anchor);
                if ($stored === null) {
                    // Ya había una prueba de este proveedor: el reintento no es un fallo.
                    $report['warnings'][] = sprintf(
                        'aviso: la marca %s ya tenía prueba de %s; se conserva la primera',
                        $job['punch_uid'],
                        $witness->code(),
                    );
                }

                continue;
            }

            $error = sprintf('%s: %s', $witness->code(), $outcome->detail);
            $permanent = $permanent || $outcome->isReview();

            if ($outcome->isReview()) {
                $report['warnings'][] = sprintf(
                    'revisión humana: la marca %s necesita que alguien mire esto en %s → %s',
                    $job['punch_uid'],
                    $witness->code(),
                    $outcome->detail,
                );
            }
        }

        if ($this->pendingWitnesses($job['punch_uid']) === []) {
            $this->queue->closeThrough($job['uid']);
            $report['sealed']++;

            return;
        }

        $this->queue->markFailed($job['uid'], $attempts, $error ?? 'faltan pruebas de uno o más proveedores', $permanent);

        if ($permanent) {
            $report['review']++;

            return;
        }

        $report['failed']++;

        if ($this->queue->hasReachedCap($attempts)) {
            $report['warnings'][] = sprintf(
                'aviso: la marca %s lleva %d intentos sin sus pruebas (tope %d) y sigue en cola; último error: %s',
                $job['punch_uid'],
                $attempts,
                $this->queue->maxAttempts(),
                $error ?? 'sin detalle',
            );
        }
    }

    private function hasProof(string $punchUid, SealingProvider $witness): bool
    {
        if ($witness->kind() === SealingProvider::KIND_RFC3161) {
            $statement = $this->pdo->prepare('SELECT 1 FROM seal WHERE punch_uid = :punch LIMIT 1');
            $statement->execute([':punch' => $punchUid]);

            return $statement->fetchColumn() !== false;
        }

        return (new AnchorStore($this->pdo))->has($punchUid, $witness->code());
    }

    private function recordHash(string $punchUid): ?string
    {
        $statement = $this->pdo->prepare('SELECT encode(record_hash, \'hex\') FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $punchUid]);
        $hash = $statement->fetchColumn();

        return $hash === false ? null : (string) $hash;
    }
}
