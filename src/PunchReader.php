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
 *
 * Esta clase sólo lee. Corregir una marca escribe otra marca y pasa por `Correccion`, que
 * llama a `Ledger::correctPunch()`; aquí no hay un solo UPDATE ni un DELETE que ofrecer.
 */
final class PunchReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Las marcas de un trabajador y un día, en orden, con la corrección que las sustituye
     * si la tienen.
     *
     * `correctable` es la regla de la cadena lineal: sólo el último eslabón se corrige, así
     * que una marca que ya tiene corrección no lo es. La marca sustituta aparece como fila
     * propia (es una marca más) y sí se puede corregir.
     *
     * @return list<array{uid: string, worker_code: string, kind: string, tipo: string, occurred_at: string, occurred_local: string, origin: string, supersedes: string|null, sealed: bool, corrected: bool, superseded_by: string|null, correction_author: string|null, correction_reason: string|null, corrected_at_local: string|null, correctable: bool}>
     */
    public function forDay(Actor $actor, string $workerCode, string $day): array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.uid, w.code AS worker_code, p.kind, p.origin, p.supersedes_uid,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    to_char(p.occurred_at AT TIME ZONE s.timezone, \'HH24:MI\') AS occurred_local,
                    (se.uid IS NOT NULL)::int AS sealed,
                    se.level AS seal_level,
                    (SELECT a.state
                       FROM anchor a
                      WHERE a.punch_uid = p.uid
                        AND NOT EXISTS (SELECT 1 FROM anchor hijo WHERE hijo.upgrades_uid = a.uid)
                      ORDER BY (a.state = \'confirmed\') DESC
                      LIMIT 1) AS anchor_state,
                    (pc.uid IS NOT NULL)::int AS corrected,
                    pc.replaces_uid AS superseded_by,
                    pc.author AS correction_author,
                    pc.reason AS correction_reason,
                    to_char(pc.corrected_at AT TIME ZONE s.timezone, \'YYYY-MM-DD HH24:MI\') AS corrected_at_local
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
               LEFT JOIN punch_correction pc ON pc.corrects_uid = p.uid
               LEFT JOIN seal se ON se.punch_uid = p.uid
              WHERE w.code = :code AND p.shift_date = :dia
              ORDER BY p.occurred_at, p.uid'
        );
        $statement->execute([':code' => $this->readableCode($actor, $workerCode), ':dia' => $day]);

        return array_map(static function (array $row): array {
            $nullable = static fn (mixed $value): ?string => $value === null ? null : (string) $value;
            $corrected = (int) $row['corrected'] === 1;

            return [
                'uid' => (string) $row['uid'],
                'worker_code' => (string) $row['worker_code'],
                'kind' => (string) $row['kind'],
                'tipo' => TipoMarca::tipoOf((string) $row['kind']),
                'occurred_at' => (string) $row['occurred_at'],
                'occurred_local' => (string) $row['occurred_local'],
                'origin' => (string) $row['origin'],
                'supersedes' => $nullable($row['supersedes_uid']),
                'sealed' => (int) $row['sealed'] === 1,
                'seal_level' => $nullable($row['seal_level']),
                'anchor_state' => $nullable($row['anchor_state']),
                'corrected' => $corrected,
                'superseded_by' => $nullable($row['superseded_by']),
                'correction_author' => $nullable($row['correction_author']),
                'correction_reason' => $nullable($row['correction_reason']),
                'corrected_at_local' => $nullable($row['corrected_at_local']),
                'correctable' => ! $corrected,
            ];
        }, $statement->fetchAll());
    }

    /**
     * El último día con marcas de ese trabajador: es el día que la pantalla abre por
     * defecto, para no tener que adivinar en qué zona horaria está mirando quien corrige.
     */
    public function lastDay(Actor $actor, string $workerCode): ?string
    {
        $statement = $this->pdo->prepare(
            'SELECT to_char(max(p.shift_date), \'YYYY-MM-DD\')
               FROM punch p JOIN worker w ON w.uid = p.worker_id
              WHERE w.code = :code'
        );
        $statement->execute([':code' => $this->readableCode($actor, $workerCode)]);
        $value = $statement->fetchColumn();

        return is_string($value) && $value !== '' ? $value : null;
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

        $limit = max(1, min($limit, 200));

        $statement = $this->pdo->prepare(
            'SELECT p.uid, w.code AS worker_code, p.kind, p.origin,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    (s.uid IS NOT NULL)::int AS sealed,
                    s.level AS seal_level,
                    alt.offset_seconds AS desfase_segundos,
                    alt.canal AS alt_canal,
                    alt.device_code AS alt_device,
                    to_char(alt.incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS alt_incorporado_en,
                    (SELECT a.state
                       FROM anchor a
                      WHERE a.punch_uid = p.uid
                        AND NOT EXISTS (SELECT 1 FROM anchor hijo WHERE hijo.upgrades_uid = a.uid)
                      ORDER BY (a.state = \'confirmed\') DESC
                      LIMIT 1) AS anchor_state
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               LEFT JOIN seal s ON s.punch_uid = p.uid
               LEFT JOIN punch_alternativo alt ON alt.punch_uid = p.uid
              WHERE w.code = :code
              ORDER BY p.occurred_at DESC
              LIMIT ' . $limit
        );
        $statement->execute([':code' => $this->readableCode($actor, $code)]);

        return array_map(static fn (array $row): array => [
            'uid' => (string) $row['uid'],
            'worker_code' => (string) $row['worker_code'],
            'kind' => (string) $row['kind'],
            'occurred_at' => (string) $row['occurred_at'],
            'origin' => (string) $row['origin'],
            'sealed' => (int) $row['sealed'] === 1,
            'seal_level' => $row['seal_level'] === null ? null : (string) $row['seal_level'],
            'anchor_state' => $row['anchor_state'] === null ? null : (string) $row['anchor_state'],
            'alternativa' => (string) $row['origin'] === 'alternativo',
            'desfase_segundos' => $row['desfase_segundos'] === null ? null : (int) $row['desfase_segundos'],
            'alt_canal' => $row['alt_canal'] === null ? null : (string) $row['alt_canal'],
            'alt_device' => $row['alt_device'] === null ? null : (string) $row['alt_device'],
            'alt_incorporado_en' => $row['alt_incorporado_en'] === null ? null : (string) $row['alt_incorporado_en'],
        ], $statement->fetchAll());
    }

    /** El alcance por rol, en un solo sitio, para que ninguna consulta se lo salte. */
    private function readableCode(Actor $actor, string $workerCode): string
    {
        $code = trim($workerCode);
        if ($code === '') {
            throw new InvalidArgumentException('Falta el código de trabajador.');
        }
        if (! $actor->mayReadPunchesOf($code)) {
            throw AccessDenied::because(sprintf(
                'La cuenta %s sólo puede leer sus propias marcas.',
                $actor->code,
            ));
        }

        return $code;
    }
}
