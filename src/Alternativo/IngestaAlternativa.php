<?php

declare(strict_types=1);

namespace OpenClockIn\Alternativo;

use OpenClockIn\Instant;
use OpenClockIn\Ledger;
use OpenClockIn\PunchRecord;
use OpenClockIn\Uuid;
use PDO;
use PDOException;
use Throwable;

/**
 * La incorporación de una marca alternativa al libro.
 *
 * Es el centro de la Disposición Séptima fracción VI: la marca tomada sin red **entra**, y
 * entra por el camino normal (`Ledger::appendPunch()`: mismo documento canónico, mismo hash,
 * mismo trigger de la base, misma cola de sellado). Lo único distinto es lo que declara:
 *
 *  · `origin = 'alternativo'`, que es un valor del campo que el canónico ya tenía;
 *  · `occurred_at` = la hora original del terminal, no `now()`. Aquí está el punto delicado:
 *    la hora no se recalcula ni se «arregla». El desvío conocido del reloj se anota al lado,
 *    en `punch_alternativo`, y se declara en el registro exportado;
 *  · `shift_date` sí se calcula, pero con el calendario del centro (`site.timezone`) aplicado
 *    a la hora original: una marca de las 23:30 del día 15 pertenece al 15 aunque se
 *    incorpore el 18.
 *
 * Idempotencia: la clave es el identificador del evento, y la decide la base
 * (`punch_alternativo.event_id UNIQUE`), no una consulta previa. La consulta previa está,
 * pero sólo para no pagar el coste de un INSERT que va a fallar; la garantía es el índice,
 * y hay un `pg_advisory_xact_lock` por evento para que dos incorporaciones simultáneas del
 * mismo evento no se peleen por el mismo hueco.
 */
final class IngestaAlternativa
{
    /** El valor de `punch.origin` que declara una marca de origen alternativo. */
    public const ORIGIN = 'alternativo';

    /** Un instante más allá de esto no es una marca: es un reloj desbocado o un error de captura. */
    public const MAX_FUTURE_SECONDS = 86400;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ?Ledger $ledger = null,
    ) {
    }

    /**
     * Incorpora el evento y devuelve la marca que quedó: la nueva, o la que ya estaba.
     *
     * `duplicado = true` significa que ese identificador de evento ya había entrado y **no**
     * se ha creado nada: se descarta el duplicado y se devuelve la marca original, para que
     * quien importa pueda comprobar que la hora conservada es la misma.
     *
     * @return array{uid: string, hash: string, occurred_at: string, event_id: string, duplicado: bool, captured_at: string, desfase_segundos: int|null, incorporado_en: string}
     *
     * @throws AlternativaRechazada si la persona o el centro no pueden fichar
     */
    public function incorporar(EventoAlternativo $evento): array
    {
        $worker = $this->persona($evento->workerCode);
        $site = $this->centro($evento->siteCode);
        $this->noInventaElFuturo($evento);

        $this->pdo->beginTransaction();
        try {
            // Dos incorporaciones del mismo evento se serializan por su identificador: sin
            // esto, las dos leerían «no existe» y una acabaría chocando contra el índice
            // único después de haber escrito la marca (y una marca de más no se puede borrar).
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:key::text, 0))')
                ->execute([':key' => 'alternativo|' . $evento->eventId]);

            $known = $this->porEvento($evento->eventId);
            if ($known !== null) {
                $this->pdo->commit();

                return $known + ['duplicado' => true];
            }

            $shiftDate = $this->diaDeTrabajo($evento->capturedAt, $site['timezone']);
            $record = new PunchRecord(
                Uuid::v4(),
                $worker['code'],
                $site['code'],
                $shiftDate,
                $evento->kind,
                $evento->capturedAt,
                self::ORIGIN,
            );

            $hash = ($this->ledger ?? new Ledger($this->pdo))->appendPunch($record);

            $statement = $this->pdo->prepare(
                'INSERT INTO punch_alternativo
                     (event_id, punch_uid, canal, device_code, captured_at, clock_reference_at, offset_seconds)
                 VALUES
                     (:event_id, :punch_uid, :canal, :device_code, :captured_at, :clock_reference_at, :offset_seconds)
                 RETURNING to_char(incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporado_en'
            );
            $statement->execute([
                ':event_id' => $evento->eventId,
                ':punch_uid' => $record->uid,
                ':canal' => $evento->canal,
                ':device_code' => $evento->deviceCode,
                ':captured_at' => Instant::toDb($evento->capturedAt),
                ':clock_reference_at' => $evento->clockReferenceAt === null
                    ? null
                    : Instant::toDb($evento->clockReferenceAt),
                ':offset_seconds' => $evento->offsetSeconds,
            ]);
            $incorporatedAt = (string) $statement->fetchColumn();

            $this->pdo->commit();
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            // Carrera perdida contra el índice único: el evento ya entró. No es un fallo,
            // es exactamente lo que la idempotencia tiene que hacer.
            if (($e->getCode() === '23505') && ($known = $this->porEvento($evento->eventId)) !== null) {
                return $known + ['duplicado' => true];
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return [
            'uid' => $record->uid,
            'hash' => $hash,
            'occurred_at' => Instant::toCanonical($evento->capturedAt),
            'event_id' => $evento->eventId,
            'duplicado' => false,
            'captured_at' => Instant::toCanonical($evento->capturedAt),
            'desfase_segundos' => $evento->offsetSeconds,
            'incorporado_en' => $incorporatedAt,
        ];
    }

    /**
     * La marca que contestó antes a este identificador de evento, si la hay.
     *
     * @return array{uid: string, hash: string, occurred_at: string, event_id: string, captured_at: string, desfase_segundos: int|null, incorporado_en: string}|null
     */
    public function porEvento(string $eventId): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.event_id,
                    a.punch_uid AS uid,
                    a.offset_seconds AS desfase_segundos,
                    encode(p.record_hash, \'hex\') AS hash,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    to_char(a.captured_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS captured_at,
                    to_char(a.incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporado_en
               FROM punch_alternativo a
               JOIN punch p ON p.uid = a.punch_uid
              WHERE a.event_id = :event_id'
        );
        $statement->execute([':event_id' => $eventId]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'uid' => (string) $row['uid'],
            'hash' => (string) $row['hash'],
            'occurred_at' => (string) $row['occurred_at'],
            'event_id' => (string) $row['event_id'],
            'captured_at' => (string) $row['captured_at'],
            'desfase_segundos' => $row['desfase_segundos'] === null ? null : (int) $row['desfase_segundos'],
            'incorporado_en' => (string) $row['incorporado_en'],
        ];
    }

    /**
     * Una marca no puede venir del futuro. No es una regla de estilo: si el terminal declaró un
     * instante imposible, lo que hay que arreglar es el terminal, y la marca no se incorpora
     * «por si acaso» metiendo una hora que no existió.
     *
     * El margen es de un día y lo dice el reloj del **servidor** (PostgreSQL), no el del proceso.
     */
    private function noInventaElFuturo(EventoAlternativo $evento): void
    {
        $now = Instant::serverClock($this->pdo)['instant'];
        $limite = $now->modify('+' . self::MAX_FUTURE_SECONDS . ' seconds');
        if ($evento->capturedAt > $limite) {
            throw AlternativaRechazada::horaFutura(
                $evento->eventId,
                Instant::toCanonical($evento->capturedAt),
                Instant::toCanonical($now),
            );
        }
    }

    /**
     * El día de trabajo de una hora declarada, en el calendario del centro.
     *
     * Lo calcula PostgreSQL con la zona del centro, igual que `Instant::serverClock()`: una
     * marca de las 23:30 en Monterrey pertenece a ese día, no al siguiente en UTC.
     */
    private function diaDeTrabajo(\DateTimeImmutable $capturedAt, string $timezone): string
    {
        $statement = $this->pdo->prepare(
            'SELECT to_char(:instante::timestamptz AT TIME ZONE :zona, \'YYYY-MM-DD\') AS dia'
        );
        $statement->execute([':instante' => Instant::toDb($capturedAt), ':zona' => $timezone]);
        $dia = $statement->fetchColumn();
        if (! is_string($dia) || $dia === '') {
            throw AlternativaRechazada::fichero('la base no pudo calcular el día de trabajo de la marca');
        }

        return $dia;
    }

    /** @return array{code: string} */
    private function persona(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT code, active::int AS activa FROM worker WHERE code = :code');
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();
        if ($row === false) {
            throw AlternativaRechazada::persona($code);
        }
        if ((int) $row['activa'] !== 1) {
            throw AlternativaRechazada::personaInactiva($code);
        }

        return ['code' => (string) $row['code']];
    }

    /** @return array{code: string, timezone: string} */
    private function centro(string $code): array
    {
        $statement = $this->pdo->prepare('SELECT code, timezone, active::int AS activo FROM site WHERE code = :code');
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();
        if ($row === false) {
            throw AlternativaRechazada::centro($code);
        }
        if ((int) $row['activo'] !== 1) {
            throw AlternativaRechazada::centroInactivo($code);
        }

        return ['code' => (string) $row['code'], 'timezone' => (string) $row['timezone']];
    }
}
