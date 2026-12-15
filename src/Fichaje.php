<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use PDO;
use Throwable;

/**
 * La puerta entre el formulario de fichaje y el libro.
 *
 * Es el eslabón que faltaba: la interfaz envía `_csrf`, `_idem` y `tipo`, y esto escribe
 * una marca de verdad con `Ledger::appendPunch()`. Tres reglas, y las tres son de producto:
 *
 *  · **La hora la pone PostgreSQL** (`now()`), en UTC y con microsegundos. El formulario
 *    no puede decidirla: `occurred_at` ni se lee de la petición. En la base no hay
 *    ninguna columna de hora que venga del cliente.
 *  · **El día de trabajo es el del calendario del centro** (`site.timezone`), también
 *    calculado por la base. Ese día entra en el hash, así que no puede depender del reloj
 *    de nadie.
 *  · **Un envío repetido no crea otra marca.** Dos redes de seguridad: el `_idem` del
 *    formulario (una marca por envío, para siempre) y la ventana de 60 s (misma persona,
 *    mismo tipo). La segunda no es un lujo: el libro es append-only, así que una marca de
 *    más no se puede borrar; sólo se puede no crear.
 */
final class Fichaje
{
    /** Ventana anti doble envío: misma persona, mismo tipo, menos de 60 s. */
    public const DUPLICATE_WINDOW_SECONDS = 60;

    /**
     * Forma del `_idem` del formulario: sin espacios y acotado, para que quepa en la
     * columna, se compare byte a byte y no sirva de basura en la base.
     */
    public const IDEM_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._:-]{0,127}$/';

    /** El instante en la forma canónica de lectura: UTC con microsegundos, no ISO de PHP. */
    private const OCCURRED_AT =
        'to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at';

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Registra la marca y devuelve la que quedó: la nueva o la que ya existía.
     *
     * `$siteCode` es el centro del terminal o el que declare el formulario; si llega
     * vacío se usa el único centro activo. La v1 no enlaza personas a centros (no hay
     * tabla para eso), así que el centro de la marca lo dice la petición.
     *
     * @return array{uid: string, hash: string, occurred_at: string, duplicada: bool}
     *
     * @throws FichajeRechazado cuando la persona o el centro no pueden fichar
     * @throws InvalidArgumentException cuando el tipo no es uno de los seis
     */
    public function registrar(
        Actor $actor,
        string $tipo,
        string $idem = '',
        string $siteCode = '',
    ): array {
        $kind = TipoMarca::kindOf(trim($tipo));
        if ($kind === null) {
            throw new InvalidArgumentException(sprintf('tipo de marca desconocido: "%s"', $tipo));
        }
        if ($actor->workerCode === null) {
            throw FichajeRechazado::withoutPerson($actor->code);
        }

        $idem = trim($idem);
        if ($idem !== '' && preg_match(self::IDEM_PATTERN, $idem) !== 1) {
            throw FichajeRechazado::badIdem();
        }

        $worker = $this->worker($actor->workerCode);
        $site = $this->site(trim($siteCode));

        $this->pdo->beginTransaction();
        try {
            // Dos peticiones con el mismo `_idem` no pueden entrelazarse: se serializan por
            // su propia clave. Sin esto las dos leerían «no existe» y una de ellas dejaría
            // una marca de más, que en este libro ya no se puede borrar.
            if ($idem !== '') {
                $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:key::text, 0))')
                    ->execute([':key' => $worker['uid'] . '|' . $idem]);
            }

            $known = $idem === '' ? null : $this->punchForIdem($worker['uid'], $idem);
            if ($known !== null) {
                $this->pdo->commit();

                return $known + ['duplicada' => true];
            }

            $recent = $this->recentSameKind($worker['uid'], $kind);
            if ($recent !== null) {
                if ($idem !== '') {
                    $this->remember($worker['uid'], $idem, $recent['uid']);
                }
                $this->pdo->commit();

                return $recent + ['duplicada' => true];
            }

            $clock = Instant::serverClock($this->pdo, $site['timezone']);
            $record = new PunchRecord(
                Uuid::v4(),
                $actor->workerCode,
                $site['code'],
                $clock['day'],
                $kind,
                $clock['instant'],
                'web',
            );

            $hash = (new Ledger($this->pdo))->appendPunch($record);

            if ($idem !== '') {
                $this->remember($worker['uid'], $idem, $record->uid);
            }

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'uid' => $record->uid,
            'hash' => $hash,
            'occurred_at' => Instant::toCanonical($record->occurredAt),
            'duplicada' => false,
        ];
    }

    /** @return array{uid: string, code: string} */
    private function worker(string $code): array
    {
        $statement = $this->pdo->prepare(
            'SELECT uid, code, active::int AS is_active FROM worker WHERE code = :code'
        );
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        if ($row === false) {
            throw FichajeRechazado::inactive('la persona ' . $code);
        }
        if ((int) $row['is_active'] !== 1) {
            throw FichajeRechazado::inactive('la persona ' . $code);
        }

        return ['uid' => (string) $row['uid'], 'code' => (string) $row['code']];
    }

    /** @return array{uid: string, code: string, timezone: string} */
    private function site(string $code): array
    {
        if ($code === '') {
            $rows = $this->pdo->query(
                'SELECT uid, code, timezone FROM site WHERE active ORDER BY code LIMIT 2'
            )->fetchAll();

            if (count($rows) !== 1) {
                // Cero centros activos es una instalación sin dónde fichar; más de uno, una
                // petición a la que le falta el dato. En los dos casos la marca no se puede
                // inventar: el centro entra en el hash.
                throw FichajeRechazado::siteRequired();
            }

            return [
                'uid' => (string) $rows[0]['uid'],
                'code' => (string) $rows[0]['code'],
                'timezone' => (string) $rows[0]['timezone'],
            ];
        }

        $statement = $this->pdo->prepare(
            'SELECT uid, code, timezone, active::int AS is_active FROM site WHERE code = :code'
        );
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        if ($row === false) {
            throw FichajeRechazado::unknownSite($code);
        }
        if ((int) $row['is_active'] !== 1) {
            throw FichajeRechazado::inactive('el centro ' . $code);
        }

        return [
            'uid' => (string) $row['uid'],
            'code' => (string) $row['code'],
            'timezone' => (string) $row['timezone'],
        ];
    }

    /**
     * La marca que contestó antes a este `_idem`, si la hay.
     *
     * @return array{uid: string, hash: string, occurred_at: string}|null
     */
    private function punchForIdem(string $workerId, string $idem): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.uid,
                    encode(p.record_hash, \'hex\') AS hash,
                    ' . self::OCCURRED_AT . '
               FROM punch_idem i
               JOIN punch p ON p.uid = i.punch_uid
              WHERE i.worker_id = :worker AND i.idem = :idem'
        );
        $statement->execute([':worker' => $workerId, ':idem' => $idem]);
        $row = $statement->fetch();

        return $row === false ? null : self::punch($row);
    }

    /**
     * La marca del mismo tipo en los últimos 60 s, si la hay. El corte lo hace la base con
     * su propio reloj, así que no depende de la hora del proceso.
     *
     * @return array{uid: string, hash: string, occurred_at: string}|null
     */
    private function recentSameKind(string $workerId, string $kind): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT p.uid,
                    encode(p.record_hash, \'hex\') AS hash,
                    ' . self::OCCURRED_AT . '
               FROM punch p
              WHERE p.worker_id = :worker
                AND p.kind = :kind
                AND p.supersedes_uid IS NULL
                AND p.occurred_at <= now()
                AND p.occurred_at > now() - make_interval(secs => :window)
              ORDER BY p.occurred_at DESC, p.uid DESC
              LIMIT 1'
        );
        $statement->execute([
            ':worker' => $workerId,
            ':kind' => $kind,
            ':window' => self::DUPLICATE_WINDOW_SECONDS,
        ]);
        $row = $statement->fetch();

        return $row === false ? null : self::punch($row);
    }

    /** Guarda qué marca contestó a este envío. El índice único es el que decide quién gana. */
    private function remember(string $workerId, string $idem, string $punchUid): void
    {
        $this->pdo->prepare(
            'INSERT INTO punch_idem (worker_id, idem, punch_uid)
             VALUES (:worker, :idem, :punch)
             ON CONFLICT (worker_id, idem) DO NOTHING'
        )->execute([':worker' => $workerId, ':idem' => $idem, ':punch' => $punchUid]);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{uid: string, hash: string, occurred_at: string}
     */
    private static function punch(array $row): array
    {
        return [
            'uid' => (string) $row['uid'],
            'hash' => (string) $row['hash'],
            'occurred_at' => (string) $row['occurred_at'],
        ];
    }
}
