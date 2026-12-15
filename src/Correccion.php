<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;

/**
 * La puerta entre la pantalla de supervisor y el libro: corregir una marca.
 *
 * No edita nada. `Ledger::correctPunch()` escribe otra marca que declara `supersedes_uid`
 * y una fila en `punch_correction` con autor y motivo; la marca corregida queda intacta.
 * Aquí sólo se deciden las cuatro cosas que el libro no puede adivinar:
 *
 *  · **Quién corrige**: el autor es la cuenta de la sesión (`Actor::code`), nunca un campo
 *    del formulario. Si el formulario manda un nombre, se ignora.
 *  · **Con qué hora**: la hora corregida se escribe como HH:MM del calendario del centro
 *    de la marca y la convierte PostgreSQL con `AT TIME ZONE` (la zona de `site.timezone`),
 *    igual que la hora de un fichaje. PHP no hace aritmética de zonas horarias aquí.
 *  · **De qué día**: la corrección no cambia el `shift_date` de la marca. Se corrige el día
 *    en que se marcó, no se traslada la marca a otro día.
 *  · **Sobre qué eslabón**: sólo el último. Una marca ya corregida no se vuelve a corregir
 *    (la base también lo impide: `UNIQUE (punch_correction.corrects_uid)`); se corrige la
 *    marca que la sustituyó.
 *
 * El motivo se guarda **tal como se escribió**: no se normaliza a NFC ni se recorta a
 * propósito, porque el texto entra en el hash de la corrección y normalizarlo ataría el
 * hash a `ext-intl` del servidor que recalcule (docs/EVIDENCE.md §3).
 */
final class Correccion
{
    /** Forma de la hora corregida: HH:MM en 24 h, la del calendario del centro. */
    public const HORA_PATTERN = '/^([01][0-9]|2[0-3]):[0-5][0-9]$/';

    /** Longitud del motivo, medida sobre el texto sin espacios de los extremos. */
    public const MOTIVO_MINIMO = 3;
    public const MOTIVO_MAXIMO = 1000;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Corrige una marca y devuelve la que la sustituye.
     *
     * @return array{uid: string, corrige_a: string, hash: string, occurred_at: string}
     *
     * @throws CorreccionRechazada cuando el formulario o la marca no permiten corregir
     * @throws AccessDenied cuando el rol no corrige marcas
     */
    public function corregir(
        Actor $actor,
        string $marcaUid,
        string $tipo,
        string $hora,
        string $motivo,
    ): array {
        if (! $actor->mayCorrectPunches()) {
            throw AccessDenied::because('Sólo supervisión y administración corrigen marcas.');
        }

        $kind = TipoMarca::kindOf(trim($tipo)) ?? throw CorreccionRechazada::unknownKind($tipo);

        $hora = trim($hora);
        if (preg_match(self::HORA_PATTERN, $hora) !== 1) {
            throw CorreccionRechazada::badTime($hora);
        }

        $problema = self::problemaDelMotivo($motivo);
        if ($problema !== null) {
            throw CorreccionRechazada::badReason($problema);
        }

        $target = $this->target(trim($marcaUid));
        if ($target === null) {
            throw CorreccionRechazada::unknownMark($marcaUid);
        }
        if ($target['corrected']) {
            throw CorreccionRechazada::alreadyCorrected($target['uid']);
        }

        $occurredAt = $this->instantOf($target['shift_date'], $hora, $target['timezone']);
        $correctedAt = Instant::serverClock($this->pdo)['instant'];

        $replacement = new PunchRecord(
            Uuid::v4(),
            $target['worker_code'],
            $target['site_code'],
            $target['shift_date'],
            $kind,
            $occurredAt,
            // El origen describe el canal del acto que se corrige; quién corrigió va en
            // `punch_correction.author`, que es donde se lee.
            $target['origin'],
            $target['uid'],
        );

        try {
            $hash = (new Ledger($this->pdo))->correctPunch(
                $replacement,
                Uuid::v4(),
                $actor->code,
                $motivo,
                $correctedAt,
            );
        } catch (PDOException $e) {
            // Dos supervisores a la vez sobre la misma marca: el que pierde choca con
            // `UNIQUE (corrects_uid)`. Es el mismo caso que el chequeo de arriba, pero
            // decidido por la base, que es la que no puede equivocarse.
            if ($e->getCode() === '23505') {
                throw CorreccionRechazada::alreadyCorrected($target['uid']);
            }
            throw $e;
        }

        return [
            'uid' => $replacement->uid,
            'corrige_a' => $target['uid'],
            'hash' => $hash,
            'occurred_at' => Instant::toCanonical($occurredAt),
        ];
    }

    /** Devuelve el motivo del rechazo, o null si el motivo sirve. */
    public static function problemaDelMotivo(string $motivo): ?string
    {
        $length = mb_strlen(trim($motivo), 'UTF-8');
        if ($length === 0) {
            return 'el motivo está vacío: hay que explicar por qué se corrige la marca';
        }
        if ($length < self::MOTIVO_MINIMO) {
            return sprintf('el motivo es demasiado corto (mínimo %d caracteres)', self::MOTIVO_MINIMO);
        }
        if ($length > self::MOTIVO_MAXIMO) {
            return sprintf('el motivo es demasiado largo (máximo %d caracteres)', self::MOTIVO_MAXIMO);
        }

        return null;
    }

    /**
     * La marca que se va a corregir, con lo que hace falta para escribir la sustituta.
     *
     * @return array{uid: string, worker_code: string, site_code: string, timezone: string, shift_date: string, origin: string, corrected: bool}|null
     */
    private function target(string $uid): ?array
    {
        try {
            Uuid::assert($uid, 'marca');
        } catch (InvalidArgumentException) {
            // Un uid con otra forma no puede existir: se contesta «no existe» y no se
            // llega a PostgreSQL, que devolvería un 22P02 (un 500 para el usuario).
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT p.uid, w.code AS worker_code, s.code AS site_code, s.timezone, p.origin,
                    to_char(p.shift_date, \'YYYY-MM-DD\') AS shift_date,
                    (c.uid IS NOT NULL)::int AS corrected
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
               LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
              WHERE p.uid = :uid'
        );
        $statement->execute([':uid' => $uid]);
        $row = $statement->fetch();

        if ($row === false) {
            return null;
        }

        return [
            'uid' => (string) $row['uid'],
            'worker_code' => (string) $row['worker_code'],
            'site_code' => (string) $row['site_code'],
            'timezone' => (string) $row['timezone'],
            'shift_date' => (string) $row['shift_date'],
            'origin' => (string) $row['origin'],
            'corrected' => (int) $row['corrected'] === 1,
        ];
    }

    /**
     * El instante de la hora corregida, en UTC.
     *
     * HH:MM es hora de pared del centro de trabajo: la convierte PostgreSQL con la zona de
     * `site.timezone`, que es la misma que decide el `shift_date` de un fichaje. Hacerlo en
     * PHP obligaría a duplicar la base de zonas y a decidir aquí qué pasa con el horario de
     * verano; hacerlo en la base deja una sola verdad.
     */
    private function instantOf(string $dia, string $hora, string $zona): DateTimeImmutable
    {
        $statement = $this->pdo->prepare(
            'SELECT to_char(((:dia || \' \' || :hora)::timestamp AT TIME ZONE :zona) AT TIME ZONE \'UTC\',
                             \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS ocurrido_utc'
        );
        $statement->execute([':dia' => $dia, ':hora' => $hora, ':zona' => $zona]);
        $value = $statement->fetchColumn();

        if (! is_string($value) || $value === '') {
            throw new RuntimeException('La base no pudo convertir la hora corregida de ' . $dia . ' ' . $hora);
        }

        return Instant::fromCanonical($value);
    }
}
