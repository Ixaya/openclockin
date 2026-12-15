<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use PDO;

/**
 * Lectura de marcas con el alcance que impone el rol.
 *
 * La regla está aquí y no en la plantilla porque una vista puede olvidarse de comprobar
 * y una consulta no: un trabajador no puede leer las marcas de otro `worker_code`. El
 * código de trabajador pedido se compara con el de su cuenta; si no coincide, no hay
 * resultado que devolver, hay un 403.
 */
final class PunchReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array{uid: string, worker_code: string, kind: string, occurred_at: string, origin: string, sealed: bool}>
     */
    public function recent(Actor $actor, ?string $workerCode = null, int $limit = 40): array
    {
        $code = $workerCode === null || trim($workerCode) === '' ? $actor->workerCode : trim($workerCode);

        if ($code === null) {
            throw new InvalidArgumentException('Esa cuenta no está enlazada a una persona que fiche.');
        }
        if (! $actor->mayReadPunchesOf($code)) {
            throw AccessDenied::because(sprintf(
                'La cuenta %s sólo puede leer sus propias marcas.',
                $actor->code,
            ));
        }

        $limit = max(1, min($limit, 200));

        $statement = $this->pdo->prepare(
            'SELECT p.uid, w.code AS worker_code, p.kind, p.origin,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    (s.uid IS NOT NULL)::int AS sealed
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               LEFT JOIN seal s ON s.punch_uid = p.uid
              WHERE w.code = :code
              ORDER BY p.occurred_at DESC
              LIMIT ' . $limit
        );
        $statement->execute([':code' => $code]);

        return array_map(static fn (array $row): array => [
            'uid' => (string) $row['uid'],
            'worker_code' => (string) $row['worker_code'],
            'kind' => (string) $row['kind'],
            'occurred_at' => (string) $row['occurred_at'],
            'origin' => (string) $row['origin'],
            'sealed' => (int) $row['sealed'] === 1,
        ], $statement->fetchAll());
    }
}
