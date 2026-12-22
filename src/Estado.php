<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * El estado que pinta la pantalla de fichaje, en una sola respuesta.
 *
 * Es la forma que ya consume la interfaz (`web/docs/API-CONTRACT.md`) y la sirve PHP desde
 * el libro real: nada de esto se calcula en el navegador.
 *
 * Lo que se decide aquí, y por qué:
 *  · La hora y el día salen de PostgreSQL (`Instant::serverClock`), nunca de PHP. El día
 *    es el del calendario del centro de trabajo, que es el que entra en `shift_date`.
 *  · El turno abierto se deriva del libro: última entrada sin corregir y, desde ahí, el
 *    tiempo efectivamente trabajado sin contar comidas ni pausas.
 *  · `sellado.activo` dice si hay un PSC configurado de verdad, no si hay cola: un
 *    transporte de pruebas no cuenta como PSC. La pantalla sólo dice «con constancia de
 *    tiempo» cuando existe el sello, y si no, «en cola de sellado».
 *  · `sellado.enCola` cuenta las marcas mostradas que todavía no tienen sello, y cada marca
 *    trae `sello.intentos`, que es lo que la cola lleva gastado en ella.
 *
 * Sólo lee. Un estado no puede cambiar el libro.
 */
final class Estado
{
    /** Marcas que se devuelven en `periodo`: las que la interfaz pinta. */
    public const PERIOD_LIMIT = 40;

    /**
     * Zona de reserva cuando no hay centro resuelto. Es la misma que usa la interfaz de
     * referencia; se puede cambiar con `OPENCLOCKIN_TIMEZONE`.
     */
    public const DEFAULT_TIMEZONE = 'America/Mexico_City';

    private const MARKS_SQL = <<<'SQL'
        SELECT p.uid,
               p.kind,
               p.origin,
               p.supersedes_uid,
               to_char(p.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS occurred_at,
               (EXTRACT(EPOCH FROM p.occurred_at) * 1000000)::bigint AS occurred_us,
               encode(p.record_hash, 'hex') AS record_hash,
               (s.uid IS NOT NULL)::int AS sealed,
               s.serial_number AS folio,
               s.policy_oid AS politica,
               to_char(s.gen_time AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS sello_utc,
               coalesce(j.attempts, 0) AS intentos,
               pc.author AS autor,
               pc.reason AS motivo,
               (ae.punch_uid IS NOT NULL)::int AS alternative,
               ae.clock_offset_seconds,
               to_char(ae.incorporated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS incorporated_at
          FROM punch p
          JOIN worker w ON w.uid = p.worker_id
          LEFT JOIN seal s ON s.punch_uid = p.uid
          LEFT JOIN seal_job j ON j.punch_uid = p.uid
          LEFT JOIN punch_correction pc ON pc.replaces_uid = p.uid
          LEFT JOIN alternative_event ae ON ae.punch_uid = p.uid
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Todo lo que necesita una pantalla. `$siteCode` es el centro del enlace del terminal
     * (o del formulario) y `$marcaUid` pide además la confirmación de esa marca.
     *
     * @return array<string, mixed> la forma de `web/docs/API-CONTRACT.md`
     */
    public function build(
        ?Actor $actor,
        string $csrf,
        string $siteCode = '',
        string $marcaUid = '',
        bool $duplicada = false,
    ): array {
        $site = $this->site($siteCode);
        if ($site === null && $actor !== null && $actor->workerCode !== null) {
            // Para quien ficha, el centro del estado es el que recibiría su marca: si el
            // enlace no dice ninguno y sólo hay uno activo, es ése. La v1 no enlaza
            // personas a centros (no hay tabla), así que esto es lo más cerca que se puede
            // estar de «el centro de esta persona». En el terminal, `?centro=` manda.
            $site = $this->singleActiveSite();
        }
        $zone = $site['timezone'] ?? self::defaultTimezone();
        $clock = Instant::serverClock($this->pdo, $zone);

        $estado = [
            'servidor' => [
                'ahoraUtc' => Instant::toCanonical($clock['instant']),
                'zona' => $zone,
                'dia' => $clock['day'],
            ],
            // El terminal por PIN es de otra pieza; hoy toda marca nace en la web.
            'modo' => 'web',
            // Quién tiene la sesión, si alguien la tiene. `null` es «no hay sesión»; una
            // cuenta con rol pero sin persona (`workerCode` null) es «esta cuenta no ficha»,
            // y la interfaz no puede confundir una cosa con la otra.
            'cuenta' => $actor === null ? null : ['codigo' => $actor->code, 'rol' => $actor->role->value],
            'trabajador' => null,
            'centro' => $site === null ? null : [
                'id' => $site['code'],
                'nombre' => $site['name'],
                'token' => $site['code'],
            ],
            'turno' => null,
            'ultima' => null,
            'acciones' => ['principal' => null, 'secundarias' => []],
            // El formulario se emite también sin identidad: el terminal necesita su token
            // CSRF antes de saber quién es, y la web lo pinta en el mismo viaje.
            'formulario' => [
                'csrf' => $csrf,
                'idem' => Uuid::v4(),
                'destino' => '/fichar',
            ],
            'confirmacion' => null,
            'sellado' => ['activo' => self::pscConfigured(), 'enCola' => 0],
            'periodo' => [],
        ];

        if ($actor === null || $actor->workerCode === null) {
            return $estado;
        }

        $estado['trabajador'] = $this->worker($actor->workerCode);

        $marks = $this->marks($actor->workerCode, self::PERIOD_LIMIT);
        $estado['turno'] = self::openStretch($marks, self::microseconds($clock['instant']));
        $estado['ultima'] = self::lastMark($marks);
        $estado['acciones'] = self::actions($estado['turno']);
        $estado['periodo'] = array_map(
            static fn (array $mark): array => self::correction($mark),
            $marks,
        );
        $estado['sellado']['enCola'] = count(array_filter($marks, static fn (array $m): bool => ! $m['sealed']));

        if ($marcaUid !== '') {
            $mark = $this->markOf($actor->workerCode, $marcaUid);
            if ($mark !== null) {
                // La confirmación es de quien fichó: la marca de otra persona no se
                // confirma ni se insinúa (el aislamiento entre trabajadores no se negocia).
                $estado['confirmacion'] = ['marca' => self::mark($mark), 'duplicada' => $duplicada];
            }
        }

        return $estado;
    }

    /** @return array{id: string, nombre: string}|null */
    private function worker(string $code): ?array
    {
        $statement = $this->pdo->prepare('SELECT code, full_name FROM worker WHERE code = :code');
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        return $row === false ? null : ['id' => (string) $row['code'], 'nombre' => (string) $row['full_name']];
    }

    /** @return array{code: string, name: string, timezone: string}|null */
    private function site(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        $statement = $this->pdo->prepare('SELECT code, name, timezone FROM site WHERE code = :code');
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        return $row === false ? null : [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'timezone' => (string) $row['timezone'],
        ];
    }

    /**
     * El único centro activo, si lo hay: es el que recibiría una marca que no declare
     * centro. Con cero o con varios, no se elige por nadie.
     *
     * @return array{code: string, name: string, timezone: string}|null
     */
    private function singleActiveSite(): ?array
    {
        $rows = $this->pdo->query('SELECT code, name, timezone FROM site WHERE active ORDER BY code LIMIT 2')->fetchAll();
        if (count($rows) !== 1) {
            return null;
        }

        return [
            'code' => (string) $rows[0]['code'],
            'name' => (string) $rows[0]['name'],
            'timezone' => (string) $rows[0]['timezone'],
        ];
    }

    /**
     * Las marcas del trabajador, la más reciente primero.
     *
     * Ojo con el tope: la jornada de un día son seis marcas, así que cuarenta cubren de
     * sobra el turno abierto. El tope está para que una pantalla no arrastre el libro
     * entero, no para partir un turno.
     *
     * @return list<array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null}>
     */
    private function marks(string $workerCode, int $limit): array
    {
        $statement = $this->pdo->prepare(
            self::MARKS_SQL . ' WHERE w.code = :code ORDER BY p.occurred_at DESC, p.uid DESC LIMIT ' . max(1, $limit)
        );
        $statement->execute([':code' => $workerCode]);

        return array_map(self::row(...), $statement->fetchAll());
    }

    /**
     * Una marca concreta, pero sólo si es de ese trabajador: es lo que hace que
     * `?marca=` de otra persona no devuelva nada.
     *
     * @return array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null}|null
     */
    private function markOf(string $workerCode, string $uid): ?array
    {
        $statement = $this->pdo->prepare(self::MARKS_SQL . ' WHERE w.code = :code AND p.uid = :uid');
        $statement->execute([':code' => $workerCode, ':uid' => $uid]);
        $row = $statement->fetch();

        return $row === false ? null : self::row($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null}
     */
    private static function row(array $row): array
    {
        $nullable = static fn (mixed $value): ?string => $value === null ? null : (string) $value;

        return [
            'uid' => (string) $row['uid'],
            'kind' => (string) $row['kind'],
            'origin' => (string) $row['origin'],
            'supersedes' => $nullable($row['supersedes_uid']),
            'occurred_at' => (string) $row['occurred_at'],
            'us' => (int) $row['occurred_us'],
            'hash' => (string) $row['record_hash'],
            'sealed' => (int) $row['sealed'] === 1,
            'folio' => $nullable($row['folio']),
            'politica' => $nullable($row['politica']),
            'sello_utc' => $nullable($row['sello_utc']),
            'intentos' => (int) $row['intentos'],
            'autor' => $nullable($row['autor']),
            'motivo' => $nullable($row['motivo']),
            'alternative' => (int) $row['alternative'] === 1,
            'clock_offset_seconds' => $row['clock_offset_seconds'] === null ? null : (int) $row['clock_offset_seconds'],
            'incorporated_at' => $nullable($row['incorporated_at']),
        ];
    }

    /**
     * @param array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null} $mark
     * @return array<string, mixed>
     */
    private static function mark(array $mark): array
    {
        $tipo = TipoMarca::tipoOf($mark['kind']);

        return [
            'id' => $mark['uid'],
            'tipo' => $tipo,
            'etiqueta' => TipoMarca::etiqueta($tipo),
            'servidorUtc' => $mark['occurred_at'],
            'origen' => $mark['origin'],
            // Una marca alterna se distingue de una en línea también en el contrato de la
            // pantalla: no es lo mismo una marca que llegó cuando se hizo que una capturada
            // sin red e incorporada después.
            'alternativa' => $mark['alternative'],
            'desvioRelojSegundos' => $mark['clock_offset_seconds'],
            'incorporadoEn' => $mark['incorporated_at'],
            'hash' => $mark['hash'],
            'sello' => [
                'estado' => $mark['sealed'] ? 'sellada' : 'en_cola',
                'folio' => $mark['folio'],
                'politica' => $mark['politica'],
                'selloUtc' => $mark['sello_utc'],
                // Intentos que la cola lleva gastados en esta marca. Mientras no haya sello,
                // es el número que explica «en cola»: 0 es recién fichada, 3 es que el PSC
                // no está contestando.
                'intentos' => (int) $mark['intentos'],
            ],
        ];
    }

    /**
     * @param array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null} $mark
     * @return array<string, mixed>
     */
    private static function correction(array $mark): array
    {
        return self::mark($mark) + [
            'autor' => $mark['autor'],
            'motivo' => $mark['motivo'],
            'corrigeA' => $mark['supersedes'],
        ];
    }

    /** La última marca, sin contar las que son corrección de otra. */
    private static function lastMark(array $marks): ?array
    {
        foreach ($marks as $mark) {
            if ($mark['supersedes'] === null) {
                return self::mark($mark);
            }
        }

        return null;
    }

    /**
     * El turno abierto: desde la última entrada sin corregir, el tiempo efectivamente
     * trabajado hasta este instante. En comida o en pausa no se acumula, y si la última
     * marca cerró el turno no hay nada abierto.
     *
     * @param list<array{uid: string, kind: string, origin: string, supersedes: string|null, occurred_at: string, us: int, hash: string, sealed: bool, folio: string|null, politica: string|null, sello_utc: string|null, intentos: int, autor: string|null, motivo: string|null}> $marks la más reciente primero
     * @return array{inicioUtc: string, trabajadoSeg: int, enComida: bool, enPausa: bool}|null
     */
    private static function openStretch(array $marks, int $nowUs): ?array
    {
        $chronological = array_reverse($marks);

        $startIndex = null;
        foreach ($chronological as $index => $mark) {
            if ($mark['supersedes'] === null && $mark['kind'] === 'in') {
                $startIndex = $index;
            }
        }
        if ($startIndex === null) {
            return null;
        }

        $stretch = array_slice($chronological, $startIndex);
        $current = $stretch[count($stretch) - 1];
        $running = in_array($current['kind'], ['in', 'meal_end', 'break_end'], true);
        $enComida = $current['kind'] === 'meal_start';
        $enPausa = $current['kind'] === 'break_start';
        if (! $running && ! $enComida && ! $enPausa) {
            return null;
        }

        $workedUs = 0;
        $since = $stretch[0]['us'];
        foreach ($stretch as $mark) {
            if ($mark['kind'] === 'meal_start' || $mark['kind'] === 'break_start') {
                if ($since !== null) {
                    $workedUs += $mark['us'] - $since;
                    $since = null;
                }
            } elseif ($mark['kind'] === 'meal_end' || $mark['kind'] === 'break_end') {
                $since = $mark['us'];
            }
        }
        if ($since !== null && $running) {
            $workedUs += max(0, $nowUs - $since);
        }

        return [
            'inicioUtc' => $stretch[0]['occurred_at'],
            'trabajadoSeg' => intdiv(max(0, $workedUs), 1000000),
            'enComida' => $enComida,
            'enPausa' => $enPausa,
        ];
    }

    /**
     * Qué se puede hacer ahora y con qué palabras se anuncia antes de hacerlo. Es la misma
     * tabla que usa la interfaz: los textos viajan desde el servidor para que la pantalla
     * no tenga que saber de estados.
     *
     * @param array{inicioUtc: string, trabajadoSeg: int, enComida: bool, enPausa: bool}|null $turno
     * @return array{principal: array<string, mixed>|null, secundarias: list<array<string, mixed>>}
     */
    private static function actions(?array $turno): array
    {
        if ($turno === null) {
            return [
                'principal' => self::action('entrada', 'Fichar entrada', 'la entrada', 'Abre el turno con la hora del servidor.', true),
                'secundarias' => [],
            ];
        }

        $exit = self::action('salida', 'Fichar salida', 'la salida', 'Cierra el turno ahora.', false);

        if ($turno['enComida']) {
            return [
                'principal' => self::action('comida_fin', 'Terminar comida', 'la vuelta de comida', 'Reanuda el turno; el tiempo de comida no se cuenta.', true),
                'secundarias' => [$exit],
            ];
        }

        if ($turno['enPausa']) {
            return [
                'principal' => self::action('pausa_fin', 'Reanudar turno', 'la vuelta de la pausa', 'Termina la pausa y sigue contando el tiempo.', true),
                'secundarias' => [$exit],
            ];
        }

        return [
            'principal' => self::action('salida', 'Fichar salida', 'la salida', 'Cierra el turno abierto y calcula la jornada.', true),
            'secundarias' => [
                self::action('comida_inicio', 'Salir a comer', 'la salida a comer', 'Detiene el cómputo hasta que vuelvas.', false),
                self::action('pausa_inicio', 'Tomar pausa', 'el inicio de la pausa', 'Detiene el cómputo hasta que vuelvas.', false),
            ],
        ];
    }

    /** @return array{tipo: string, etiqueta: string, que: string, detalle: string, principal: bool} */
    private static function action(string $tipo, string $etiqueta, string $que, string $detalle, bool $principal): array
    {
        return [
            'tipo' => $tipo,
            'etiqueta' => $etiqueta,
            'que' => $que,
            'detalle' => $detalle,
            'principal' => $principal,
        ];
    }

    private static function microseconds(DateTimeImmutable $instant): int
    {
        return (int) $instant->format('U') * 1000000 + (int) $instant->format('u');
    }

    /**
     * ¿Hay un PSC de verdad configurado? No basta con que la cola funcione: la TSA local de
     * pruebas emite tokens que no acreditan nada ante nadie, así que para la pantalla no
     * cuenta como PSC.
     */
    private static function pscConfigured(): bool
    {
        $url = getenv('OPENCLOCKIN_PSC_URL');

        return $url !== false && trim($url) !== '';
    }

    private static function defaultTimezone(): string
    {
        $configured = trim((string) getenv('OPENCLOCKIN_TIMEZONE'));
        if ($configured !== '' && in_array($configured, DateTimeZone::listIdentifiers(), true)) {
            return $configured;
        }

        return self::DEFAULT_TIMEZONE;
    }
}
