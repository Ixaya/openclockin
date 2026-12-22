<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Registro alternativo (STPS, Disposiciones Cuarta y Séptima, fracción VI).
 *
 * Qué hace y qué no:
 *  · **Recibe** un evento capturado sin red (kiosko) o en un fichero de contingencia, lo
 *    valida, comprueba su firma y lo deja en `alternative_event`.
 *  · **Incorpora** el evento al libro por el camino normal (`Ledger::appendPunch()`), con la
 *    hora original como `occurred_at`. No hay una segunda forma de escribir marcas.
 *  · **No inventa la hora**: si el terminal declara un desvío de reloj, se guarda tal cual
 *    (`clock_offset_seconds`) y se publica; lo que se incorpora es el instante del último
 *    reloj de referencia sincronizado, no la hora de pared desviada.
 *  · **Idempotencia por `event_uid`**: es la PK de la bandeja y el uid de la marca. Un evento
 *    repetido se descarta (cuenta como duplicado) y no crea otra fila en `punch`.
 *
 * La marca conserva el `origin` del canal (`terminal` para kiosko, `api` para fichero) porque
 * el documento canónico v1 no cambia; que sea alternativa se lee de esta bandeja por
 * `punch_uid`. Añadir un `origin='alternativo'` habría cambiado los hashes ya emitidos y, aun
 * así, no guardaría ni el desvío ni la hora de incorporación.
 */
final class Alternativa
{
    public const SOURCE_KIOSK = 'kiosk';
    public const SOURCE_FILE = 'file';

    /** Versión del mensaje firmado. Si cambia el formato, cambia esta cadena. */
    public const FIRMA_PREFIJO = 'openclockin/alternativa/v1';

    /** Tope por lote: acota lo que una petición o un fichero puede traer de golpe. */
    public const MAX_EVENTOS = 500;

    /** Rango del desvío declarado: un día. Más que eso no es un reloj desviado, es un error. */
    public const MAX_DESVIO_SEGUNDOS = 86400;

    /** @var array<int, string> campos del evento, en el orden del mensaje firmado */
    public const CAMPOS_FIRMA = [
        'event_uid',
        'terminal_code',
        'worker_code',
        'site_code',
        'tipo',
        'occurred_at',
        'captured_at',
        'clock_reference_at',
        'clock_offset_seconds',
        'source',
    ];

    private readonly string $clave;

    public function __construct(private readonly PDO $pdo, ?string $clave = null)
    {
        $this->clave = $clave ?? self::claveDelEntorno();
    }

    public static function claveDelEntorno(): string
    {
        $clave = getenv('OPENCLOCKIN_ALTERNATIVE_KEY');

        return is_string($clave) ? trim($clave) : '';
    }

    public static function configurada(?string $clave = null): bool
    {
        return ($clave ?? self::claveDelEntorno()) !== '';
    }

    /**
     * Incorpora un lote. Cada evento va en su propia transacción: uno mal formado no impide
     * que los demás entren, y uno que falla a mitad no deja una marca a medias.
     *
     * @param list<array<string, mixed>> $eventos
     * @return array{incorporadas: list<string>, duplicadas: list<string>, rechazadas: list<array{event_uid: string, motivo: string}>, marcas: array<string, array{uid: string, hash: string, occurred_at: string, incorporated_at: string}>}
     */
    public function incorporar(array $eventos, string $source): array
    {
        if (! in_array($source, [self::SOURCE_KIOSK, self::SOURCE_FILE], true)) {
            throw new InvalidArgumentException('origen de incorporación desconocido: ' . $source);
        }
        if (count($eventos) > self::MAX_EVENTOS) {
            throw new InvalidArgumentException(sprintf(
                'un lote de registro alternativo admite %d eventos como máximo; llegaron %d',
                self::MAX_EVENTOS,
                count($eventos),
            ));
        }
        if (! self::configurada($this->clave)) {
            throw new RuntimeException(
                'Falta OPENCLOCKIN_ALTERNATIVE_KEY: sin clave no se puede comprobar la firma de un evento alternativo.'
            );
        }

        $resultado = ['incorporadas' => [], 'duplicadas' => [], 'rechazadas' => [], 'marcas' => []];

        foreach ($eventos as $indice => $evento) {
            $etiqueta = is_array($evento) && is_string($evento['event_uid'] ?? null)
                ? $evento['event_uid']
                : 'evento#' . $indice;

            try {
                $normalizado = $this->validar($evento, $source);
            } catch (InvalidArgumentException $e) {
                $resultado['rechazadas'][] = ['event_uid' => $etiqueta, 'motivo' => $e->getMessage()];
                continue;
            }

            try {
                $estado = $this->incorporarUno($normalizado);
            } catch (InvalidArgumentException $e) {
                // Persona o centro inactivo, o una regla de la base: el evento no entra, y el
                // motivo viaja para que el terminal no lo borre de su cola.
                $resultado['rechazadas'][] = ['event_uid' => $normalizado['event_uid'], 'motivo' => $e->getMessage()];
                continue;
            }

            if ($estado['estado'] === 'duplicada') {
                $resultado['duplicadas'][] = $normalizado['event_uid'];
                continue;
            }

            $resultado['incorporadas'][] = $normalizado['event_uid'];
            $resultado['marcas'][$normalizado['event_uid']] = $estado['marca'];
        }

        return $resultado;
    }

    /**
     * Valida un evento y devuelve su forma normalizada. La firma se comprueba aquí, antes de
     * tocar la base: un fichero manipulado no llega ni a la bandeja.
     *
     * @param array<string, mixed> $evento
     * @return array{event_uid: string, terminal_code: string, worker_code: string, site_code: string, tipo: string, kind: string, occurred_at: string, captured_at: string, clock_reference_at: string|null, clock_offset_seconds: int, source: string}
     */
    public function validar(array $evento, string $source): array
    {
        if (! self::configurada($this->clave)) {
            throw new InvalidArgumentException('falta OPENCLOCKIN_ALTERNATIVE_KEY para comprobar la firma');
        }

        $eventUid = self::textoObligatorio($evento, 'event_uid');
        Uuid::assert($eventUid, 'event_uid');

        $terminal = self::textoObligatorio($evento, 'terminal_code');
        PunchRecord::assertCode($terminal, 'terminal_code');

        $worker = self::textoObligatorio($evento, 'worker_code');
        PunchRecord::assertCode($worker, 'worker_code');

        $site = self::textoObligatorio($evento, 'site_code');
        PunchRecord::assertCode($site, 'site_code');

        $tipo = self::textoObligatorio($evento, 'tipo');
        $kind = TipoMarca::kindOf($tipo);
        if ($kind === null) {
            throw new InvalidArgumentException('tipo de marca desconocido: ' . $tipo);
        }

        $occurred = Instant::toCanonical(self::instanteObligatorio($evento, 'occurred_at'));
        $captured = Instant::toCanonical(self::instanteObligatorio($evento, 'captured_at'));

        $referencia = null;
        if (isset($evento['clock_reference_at']) && $evento['clock_reference_at'] !== '') {
            if (! is_string($evento['clock_reference_at'])) {
                throw new InvalidArgumentException('clock_reference_at inválido');
            }
            $referencia = Instant::toCanonical(Instant::fromCanonical($evento['clock_reference_at']));
        }

        $desvio = $evento['clock_offset_seconds'] ?? null;
        if (! is_int($desvio) && ! (is_string($desvio) && preg_match('/^-?\d{1,6}$/', $desvio) === 1)) {
            throw new InvalidArgumentException('clock_offset_seconds tiene que ser un número entero de segundos');
        }
        $desvio = (int) $desvio;
        if ($desvio < -self::MAX_DESVIO_SEGUNDOS || $desvio > self::MAX_DESVIO_SEGUNDOS) {
            throw new InvalidArgumentException('clock_offset_seconds fuera del rango admitido (un día)');
        }

        $origen = self::textoObligatorio($evento, 'source');
        if ($origen !== $source) {
            throw new InvalidArgumentException(sprintf(
                'el evento declara origen "%s" y se está incorporando como "%s"',
                $origen,
                $source,
            ));
        }

        $firma = self::textoObligatorio($evento, 'signature');
        if (preg_match('/^[0-9a-f]{64}$/', $firma) !== 1) {
            throw new InvalidArgumentException('signature tiene que ser HMAC-SHA256 en hexadecimal');
        }

        $normalizado = [
            'event_uid' => $eventUid,
            'terminal_code' => $terminal,
            'worker_code' => $worker,
            'site_code' => $site,
            'tipo' => $tipo,
            'kind' => $kind,
            'occurred_at' => $occurred,
            'captured_at' => $captured,
            'clock_reference_at' => $referencia,
            'clock_offset_seconds' => $desvio,
            'source' => $origen,
        ];

        $esperada = self::firmar($normalizado, $this->clave);
        if (! hash_equals($esperada, $firma)) {
            throw new InvalidArgumentException('la firma del evento no corresponde a su contenido');
        }

        return $normalizado;
    }

    /**
     * Firma un evento con la clave de la instalación. El mensaje es el mismo que arma el
     * kiosko y el mismo que verifica `validar()`: prefijo de versión y los campos en orden,
     * unidos por `|`. `clock_reference_at` vacío se firma como cadena vacía.
     *
     * @param array<string, mixed> $evento
     */
    public static function firmar(array $evento, string $clave): string
    {
        $mensaje = [self::FIRMA_PREFIJO];
        foreach (self::CAMPOS_FIRMA as $campo) {
            $valor = $evento[$campo] ?? '';
            if ($campo === 'clock_offset_seconds') {
                $mensaje[] = (string) (int) $valor;
                continue;
            }
            if ($campo === 'clock_reference_at' && $valor === null) {
                $mensaje[] = '';
                continue;
            }
            $mensaje[] = (string) $valor;
        }

        return hash_hmac('sha256', implode('|', $mensaje), $clave);
    }

    /**
     * La marca ya incorporada de un evento, o null si no existe.
     *
     * @return array{event_uid: string, source: string, terminal_code: string, clock_reference_at: string|null, captured_at: string, clock_offset_seconds: int, incorporated_at: string, occurred_at: string}|null
     */
    public function deMarca(string $punchUid): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT event_uid, source, terminal_code,
                    to_char(clock_reference_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS clock_reference_at,
                    to_char(captured_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS captured_at,
                    clock_offset_seconds,
                    to_char(incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporated_at,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at
               FROM alternative_event
              WHERE punch_uid = :uid AND incorporated_at IS NOT NULL'
        );
        $statement->execute([':uid' => $punchUid]);
        $row = $statement->fetch();

        return $row === false ? null : self::anotacion($row);
    }

    /**
     * Las anotaciones de varias marcas a la vez, para no hacer una consulta por fila al
     * pintar una pantalla o al armar el recibo.
     *
     * @param list<string> $punchUids
     * @return array<string, array{event_uid: string, source: string, terminal_code: string, clock_reference_at: string|null, captured_at: string, clock_offset_seconds: int, incorporated_at: string, occurred_at: string}>
     */
    public function deMarcas(array $punchUids): array
    {
        $uids = array_values(array_unique(array_filter($punchUids, static fn (string $uid): bool => $uid !== '')));
        if ($uids === []) {
            return [];
        }

        $marcadores = implode(',', array_fill(0, count($uids), '?'));
        $statement = $this->pdo->prepare(
            'SELECT punch_uid, event_uid, source, terminal_code,
                    to_char(clock_reference_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS clock_reference_at,
                    to_char(captured_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS captured_at,
                    clock_offset_seconds,
                    to_char(incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporated_at,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at
               FROM alternative_event
              WHERE incorporated_at IS NOT NULL AND punch_uid IN (' . $marcadores . ')'
        );
        $statement->execute($uids);

        $anotaciones = [];
        foreach ($statement->fetchAll() as $row) {
            $anotaciones[(string) $row['punch_uid']] = self::anotacion($row);
        }

        return $anotaciones;
    }

    /**
     * Bandeja para la pantalla de administración: pendientes primero, luego las incorporadas
     * más recientes.
     *
     * @return list<array<string, mixed>>
     */
    public function listado(int $limit = 100): array
    {
        $limit = max(1, min($limit, 500));
        $statement = $this->pdo->query(
            'SELECT event_uid, terminal_code, source, worker_code, site_code, kind,
                    to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    to_char(captured_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS captured_at,
                    clock_offset_seconds,
                    to_char(received_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS received_at,
                    punch_uid,
                    to_char(incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporated_at
               FROM alternative_event
              ORDER BY (punch_uid IS NOT NULL), received_at DESC
              LIMIT ' . $limit
        );

        return array_map(static function (array $row): array {
            $nullable = static fn (mixed $value): ?string => $value === null ? null : (string) $value;

            return [
                'event_uid' => (string) $row['event_uid'],
                'terminal_code' => (string) $row['terminal_code'],
                'source' => (string) $row['source'],
                'worker_code' => (string) $row['worker_code'],
                'site_code' => (string) $row['site_code'],
                'kind' => (string) $row['kind'],
                'tipo' => TipoMarca::tipoOf((string) $row['kind']),
                'occurred_at' => (string) $row['occurred_at'],
                'captured_at' => (string) $row['captured_at'],
                'clock_offset_seconds' => (int) $row['clock_offset_seconds'],
                'received_at' => (string) $row['received_at'],
                'punch_uid' => $nullable($row['punch_uid']),
                'incorporated_at' => $nullable($row['incorporated_at']),
                'pendiente' => $row['punch_uid'] === null,
            ];
        }, $statement->fetchAll());
    }

    /** @return array{pendientes: int, incorporadas: int} */
    public function resumen(): array
    {
        $row = $this->pdo->query(
            'SELECT count(*) FILTER (WHERE punch_uid IS NULL)::int AS pendientes,
                    count(*) FILTER (WHERE punch_uid IS NOT NULL)::int AS incorporadas
               FROM alternative_event'
        )->fetch();

        return [
            'pendientes' => (int) ($row['pendientes'] ?? 0),
            'incorporadas' => (int) ($row['incorporadas'] ?? 0),
        ];
    }

    /**
     * @param array{event_uid: string, terminal_code: string, worker_code: string, site_code: string, tipo: string, kind: string, occurred_at: string, captured_at: string, clock_reference_at: string|null, clock_offset_seconds: int, source: string} $evento
     * @return array{estado: 'incorporada'|'duplicada', marca: array{uid: string, hash: string, occurred_at: string, incorporated_at: string}}
     */
    private function incorporarUno(array $evento): array
    {
        $this->pdo->beginTransaction();
        try {
            // Dos entregas del mismo evento no pueden entrelazarse: el cerrojo va por su uid.
            $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtextextended(:key::text, 0))')
                ->execute([':key' => 'alternativa|' . $evento['event_uid']]);

            $existe = $this->pdo->prepare('SELECT 1 FROM alternative_event WHERE event_uid = :uid');
            $existe->execute([':uid' => $evento['event_uid']]);
            if ($existe->fetchColumn() !== false) {
                $this->pdo->commit();

                return ['estado' => 'duplicada', 'marca' => [
                    'uid' => $evento['event_uid'],
                    'hash' => '',
                    'occurred_at' => $evento['occurred_at'],
                    'incorporated_at' => '',
                ]];
            }

            $worker = $this->activo('worker', $evento['worker_code']);
            $site = $this->activo('site', $evento['site_code']);
            if ($worker === null) {
                throw new InvalidArgumentException('la persona ' . $evento['worker_code'] . ' no existe o está inactiva');
            }
            if ($site === null) {
                throw new InvalidArgumentException('el centro ' . $evento['site_code'] . ' no existe o está inactivo');
            }

            $dia = $this->diaDeTrabajo($evento['occurred_at'], $site['timezone']);

            $payload = CanonicalJson::encode([
                'canon' => self::FIRMA_PREFIJO,
                'event_uid' => $evento['event_uid'],
                'terminal_code' => $evento['terminal_code'],
                'worker_code' => $evento['worker_code'],
                'site_code' => $evento['site_code'],
                'tipo' => $evento['tipo'],
                'kind' => $evento['kind'],
                'occurred_at' => $evento['occurred_at'],
                'captured_at' => $evento['captured_at'],
                'clock_reference_at' => $evento['clock_reference_at'],
                'clock_offset_seconds' => $evento['clock_offset_seconds'],
                'source' => $evento['source'],
                'signature' => self::firmar($evento, $this->clave),
            ]);

            $this->pdo->prepare(
                'INSERT INTO alternative_event
                     (event_uid, terminal_code, source, worker_code, site_code, kind, occurred_at, captured_at,
                      clock_reference_at, clock_offset_seconds, signature, payload, payload_sha256)
                 VALUES
                     (:event_uid, :terminal_code, :source, :worker_code, :site_code, :kind, :occurred_at, :captured_at,
                      :clock_reference_at, :clock_offset_seconds, :signature, :payload, decode(:payload_sha256, \'hex\'))'
            )->execute([
                ':event_uid' => $evento['event_uid'],
                ':terminal_code' => $evento['terminal_code'],
                ':source' => $evento['source'],
                ':worker_code' => $evento['worker_code'],
                ':site_code' => $evento['site_code'],
                ':kind' => $evento['kind'],
                ':occurred_at' => Instant::toDb(Instant::fromCanonical($evento['occurred_at'])),
                ':captured_at' => Instant::toDb(Instant::fromCanonical($evento['captured_at'])),
                ':clock_reference_at' => $evento['clock_reference_at'] === null
                    ? null
                    : Instant::toDb(Instant::fromCanonical($evento['clock_reference_at'])),
                ':clock_offset_seconds' => $evento['clock_offset_seconds'],
                ':signature' => self::firmar($evento, $this->clave),
                ':payload' => $payload,
                ':payload_sha256' => hash('sha256', $payload),
            ]);

            // La marca entra por el mismo camino que una en línea: mismo hash, mismo trigger,
            // misma cola de sellado. Lo único distinto es el instante declarado y su anotación.
            $record = new PunchRecord(
                $evento['event_uid'],
                $evento['worker_code'],
                $evento['site_code'],
                $dia,
                $evento['kind'],
                Instant::fromCanonical($evento['occurred_at']),
                $evento['source'] === self::SOURCE_KIOSK ? 'terminal' : 'api',
            );
            $hash = (new Ledger($this->pdo))->appendPunch($record);

            $incorporated = $this->pdo->prepare(
                'UPDATE alternative_event
                    SET punch_uid = :punch_uid, incorporated_at = now()
                  WHERE event_uid = :event_uid AND punch_uid IS NULL
              RETURNING to_char(incorporated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS incorporated_at'
            );
            $incorporated->execute([':punch_uid' => $record->uid, ':event_uid' => $evento['event_uid']]);
            $fila = $incorporated->fetch();
            if ($fila === false) {
                throw new RuntimeException('la incorporación no dejó la anotación del evento ' . $evento['event_uid']);
            }

            $this->pdo->commit();

            return ['estado' => 'incorporada', 'marca' => [
                'uid' => $record->uid,
                'hash' => $hash,
                'occurred_at' => Instant::toCanonical($record->occurredAt),
                'incorporated_at' => (string) $fila['incorporated_at'],
            ]];
        } catch (InvalidArgumentException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{uid: string, timezone: string}|null */
    private function activo(string $tabla, string $code): ?array
    {
        if (! in_array($tabla, ['worker', 'site'], true)) {
            throw new RuntimeException('Tabla no permitida: ' . $tabla);
        }
        $columnas = $tabla === 'site' ? 'uid, timezone' : 'uid';
        $statement = $this->pdo->prepare(
            sprintf('SELECT %s FROM %s WHERE code = :code AND active', $columnas, $tabla)
        );
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();
        if ($row === false) {
            return null;
        }

        return [
            'uid' => (string) $row['uid'],
            'timezone' => $tabla === 'site' ? (string) $row['timezone'] : 'UTC',
        ];
    }

    /** El día de trabajo lo decide PostgreSQL con la zona del centro, como en un fichaje. */
    private function diaDeTrabajo(string $occurredAt, string $timezone): string
    {
        $statement = $this->pdo->prepare(
            'SELECT to_char((:instante::timestamptz AT TIME ZONE :zona)::date, \'YYYY-MM-DD\') AS dia'
        );
        $statement->execute([':instante' => $occurredAt, ':zona' => $timezone]);
        $dia = $statement->fetchColumn();
        if (! is_string($dia) || $dia === '') {
            throw new RuntimeException('La base no pudo calcular el día de trabajo del evento alternativo');
        }

        return $dia;
    }

    /**
     * @param array<string, mixed> $row
     * @return array{event_uid: string, source: string, terminal_code: string, clock_reference_at: string|null, captured_at: string, clock_offset_seconds: int, incorporated_at: string, occurred_at: string}
     */
    private static function anotacion(array $row): array
    {
        return [
            'event_uid' => (string) $row['event_uid'],
            'source' => (string) $row['source'],
            'terminal_code' => (string) $row['terminal_code'],
            'clock_reference_at' => $row['clock_reference_at'] === null ? null : (string) $row['clock_reference_at'],
            'captured_at' => (string) $row['captured_at'],
            'clock_offset_seconds' => (int) $row['clock_offset_seconds'],
            'incorporated_at' => (string) $row['incorporated_at'],
            'occurred_at' => (string) $row['occurred_at'],
        ];
    }

    /** @param array<string, mixed> $evento */
    private static function textoObligatorio(array $evento, string $campo): string
    {
        $valor = $evento[$campo] ?? null;
        if (! is_string($valor) || trim($valor) === '') {
            throw new InvalidArgumentException('falta ' . $campo . ' en el evento alternativo');
        }

        return trim($valor);
    }

    /** @param array<string, mixed> $evento */
    private static function instanteObligatorio(array $evento, string $campo): \DateTimeImmutable
    {
        $valor = self::textoObligatorio($evento, $campo);

        return Instant::fromCanonical($valor);
    }
}
