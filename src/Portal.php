<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use PDO;

/**
 * El día visto desde el portal administrativo: quién está fichado, qué marcas hay y en qué
 * estado va cada sello.
 *
 * Es **sólo lectura** y no calcula horas trabajadas: eso es del informe (`Informe`), y tener
 * dos maneras de contar lo mismo es cómo se acaba enseñando una cifra en una pantalla y otra
 * distinta en la de al lado. Lo único que se deriva aquí es lo que la tarjeta de turnos pide
 * explícito y se puede leer en el libro sin aritmética de tiempo:
 *
 *  · `entrada`: la primera marca `in` vigente del día.
 *  · `salida`: la última marca `out` vigente del día.
 *  · `enCurso`: el día termina con el tramo abierto —la última marca de entrada o salida es
 *    una entrada—, que es exactamente la condición con la que el informe cierra ese día con
 *    `jornada_incompleta`, para que las dos pantallas no puedan discrepar. Nótese que **no**
 *    es «hay entrada y no hay salida»: quien sale a las 12:00 y vuelve a las 13:00 tiene
 *    salida y está en turno.
 *
 * Lo que sí se decide aquí:
 *  · **El día.** Por omisión, el del calendario del centro, que lo da PostgreSQL
 *    (`Instant::serverClock`) igual que en `shift_date`. Nunca el reloj del proceso web.
 *  · **Las horas locales** (`HH:MM`). Las calcula PostgreSQL con `site.timezone`, como el
 *    informe; PHP no formatea fechas.
 *  · **Qué es vigente.** Una marca corregida no cuenta: cuenta la que la sustituye. Es la
 *    misma condición que `Informe` y que la vista `punch_status` (`docs/EVIDENCE.md` §6),
 *    escrita sobre las tablas base porque el rol de la aplicación tiene `SELECT` sobre ellas.
 *  · **El estado del sello**, tal cual: `sellada` sólo con token en `seal`; si no, `en_cola`
 *    con los intentos que lleva la cola. La pantalla no puede inventar un sello que no existe.
 *
 * El alcance del rol no se negocia: el portal enseña el día de todo el equipo, así que un
 * trabajador no lo lee (`AccessDenied`).
 */
final class Portal
{
    /**
     * Las marcas vigentes de un día, con su sello y su centro. `hora_local` es la hora del
     * centro de la marca, que es la que se lee; `occurred_at` es el instante exacto, que es
     * el que puede contrastarse con el libro.
     */
    private const MARCAS_DEL_DIA = <<<'SQL'
        SELECT w.code AS worker_code,
               p.uid,
               p.kind,
               p.origin,
               p.supersedes_uid,
               s.code AS site_code,
               to_char(p.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS occurred_at,
               to_char(p.occurred_at AT TIME ZONE s.timezone, 'HH24:MI') AS hora_local,
               (se.uid IS NOT NULL)::int AS sealed,
               se.serial_number AS folio,
               se.policy_oid AS politica,
               to_char(se.gen_time AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS sello_utc,
               coalesce(j.attempts, 0) AS intentos
          FROM punch p
          JOIN worker w ON w.uid = p.worker_id
          JOIN site s ON s.uid = p.site_id
          LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
          LEFT JOIN seal se ON se.punch_uid = p.uid
          LEFT JOIN seal_job j ON j.punch_uid = p.uid
         WHERE c.uid IS NULL
           AND p.shift_date = :dia
        SQL;

    /** La última marca vigente de cada persona, sea del día que sea. */
    private const ULTIMA_POR_TRABAJADOR = <<<'SQL'
        SELECT DISTINCT ON (w.code)
               w.code AS worker_code,
               p.kind,
               p.shift_date AS dia,
               to_char(p.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS occurred_at,
               to_char(p.occurred_at AT TIME ZONE s.timezone, 'HH24:MI') AS hora_local,
               (se.uid IS NOT NULL)::int AS sealed,
               se.serial_number AS folio,
               coalesce(j.attempts, 0) AS intentos
          FROM punch p
          JOIN worker w ON w.uid = p.worker_id
          JOIN site s ON s.uid = p.site_id
          LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
          LEFT JOIN seal se ON se.punch_uid = p.uid
          LEFT JOIN seal_job j ON j.punch_uid = p.uid
         WHERE c.uid IS NULL
         ORDER BY w.code, p.occurred_at DESC, p.uid DESC
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Todo lo que pintan `/admin` y `/admin/turnos` en una sola respuesta.
     *
     * @param string $dia día de trabajo (`AAAA-MM-DD`); vacío = el del centro, el mismo que
     *                    usaría una marca nueva.
     * @param string $siteCode centro que se mira; vacío = todos los centros.
     * @return array<string, mixed>
     */
    public function build(Actor $actor, string $dia = '', string $siteCode = ''): array
    {
        if (! $actor->role->mayReadOthersPunches()) {
            throw AccessDenied::because('El portal enseña el día de todo el equipo: hace falta ser supervisor o administrador.');
        }

        $site = $this->site($siteCode);
        if ($site === null) {
            // Sin centro en la petición, el portal mira el único centro activo: es el mismo
            // criterio que usa `Estado` para el centro de una marca, y evita que una
            // instalación de un solo centro tenga que repetirlo en cada enlace.
            $site = $this->singleActiveSite();
        }
        $zona = $site['timezone'] ?? self::defaultTimezone();
        $clock = Instant::serverClock($this->pdo, $zona);
        $dia = self::diaPedido($dia, (string) $clock['day']);

        $marcas = $this->marcasDelDia($dia, $site['code'] ?? '');
        $ultimas = $this->ultimasMarcas();
        $trabajadores = [];
        $enTurno = 0;
        $totalMarcas = 0;

        foreach ($this->trabajadores() as $trabajador) {
            $delDia = $marcas[$trabajador['codigo']] ?? [];
            $entrada = null;
            $salida = null;
            // El estado del tramo, marca a marca: sólo `in` lo abre y sólo `out` lo cierra, igual
            // que el autómata de `Informe::dia()`. Las pausas no lo cambian, así que con la
            // última entrada o salida del día basta para saber cómo termina.
            $abierto = false;
            foreach ($delDia as $marca) {
                if ($marca['tipo'] === 'entrada') {
                    $entrada ??= $marca['horaLocal'];
                    $abierto = true;

                    continue;
                }
                if ($marca['tipo'] === 'salida') {
                    $salida = $marca['horaLocal'];
                    $abierto = false;
                }
            }

            $enCurso = $abierto;
            if ($enCurso) {
                $enTurno++;
            }
            $totalMarcas += count($delDia);

            $trabajadores[] = [
                'codigo' => $trabajador['codigo'],
                'nombre' => $trabajador['nombre'],
                'activo' => $trabajador['activo'],
                'estado' => $enCurso ? 'en_turno' : 'sin_turno',
                'entrada' => $entrada,
                'salida' => $salida,
                'enCurso' => $enCurso,
                'ultima' => $ultimas[$trabajador['codigo']] ?? null,
                'marcas' => $delDia,
            ];
        }

        return [
            'servidor' => [
                'ahoraUtc' => Instant::toCanonical($clock['instant']),
                'zona' => $zona,
                'dia' => (string) $clock['day'],
            ],
            'dia' => $dia,
            'centro' => $site === null ? null : [
                'id' => $site['code'],
                'nombre' => $site['name'],
                'token' => $site['code'],
            ],
            // El mismo criterio que `/api/estado`: hay PSC de verdad o no lo hay. Aquí no
            // hay token de pruebas que valga, así que la pantalla puede decir «Sello de
            // pruebas» sin mentir.
            'sellado' => ['activo' => self::pscConfigured()],
            'trabajadores' => $trabajadores,
            'totales' => [
                'trabajadores' => count($trabajadores),
                'enTurno' => $enTurno,
                'sinTurno' => count($trabajadores) - $enTurno,
                'marcas' => $totalMarcas,
            ],
        ];
    }

    /**
     * Los trabajadores de la base, en orden de código. Entran también los desactivados: el
     * portal es la lista de la base, no la de quien puede fichar hoy, y esconderlos haría
     * desaparecer marcas que existen.
     *
     * @return list<array{codigo: string, nombre: string, activo: bool}>
     */
    private function trabajadores(): array
    {
        $rows = $this->pdo->query('SELECT code, full_name, active FROM worker ORDER BY code')->fetchAll();

        return array_map(
            static fn (array $row): array => [
                'codigo' => (string) $row['code'],
                'nombre' => (string) $row['full_name'],
                'activo' => (bool) $row['active'],
            ],
            $rows,
        );
    }

    /**
     * Las marcas vigentes del día, agrupadas por código y en orden cronológico (que es como
     * se lee un turno: entrada, comida, salida).
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function marcasDelDia(string $dia, string $siteCode): array
    {
        $sql = self::MARCAS_DEL_DIA;
        $parametros = [':dia' => $dia];
        if ($siteCode !== '') {
            $sql .= ' AND s.code = :centro';
            $parametros[':centro'] = $siteCode;
        }
        $sql .= ' ORDER BY w.code, p.occurred_at, p.uid';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($parametros);

        $porTrabajador = [];
        foreach ($statement->fetchAll() as $row) {
            $porTrabajador[(string) $row['worker_code']][] = self::marca($row);
        }

        return $porTrabajador;
    }

    /**
     * La última marca vigente de cada persona, con su día: así una persona sin marcas hoy no
     * aparece como si nunca hubiera fichado.
     *
     * @return array<string, array<string, mixed>>
     */
    private function ultimasMarcas(): array
    {
        $ultimas = [];
        foreach ($this->pdo->query(self::ULTIMA_POR_TRABAJADOR)->fetchAll() as $row) {
            $tipo = TipoMarca::tipoOf((string) $row['kind']);
            $ultimas[(string) $row['worker_code']] = [
                'tipo' => $tipo,
                'etiqueta' => TipoMarca::etiqueta($tipo),
                'dia' => (string) $row['dia'],
                'horaLocal' => (string) $row['hora_local'],
                'servidorUtc' => (string) $row['occurred_at'],
                'sello' => self::sello($row),
            ];
        }

        return $ultimas;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function marca(array $row): array
    {
        $tipo = TipoMarca::tipoOf((string) $row['kind']);

        return [
            'id' => (string) $row['uid'],
            'tipo' => $tipo,
            'etiqueta' => TipoMarca::etiqueta($tipo),
            'horaLocal' => (string) $row['hora_local'],
            'servidorUtc' => (string) $row['occurred_at'],
            'centro' => (string) $row['site_code'],
            'origen' => (string) $row['origin'],
            'sello' => self::sello($row),
            'corrigeA' => $row['supersedes_uid'] === null ? null : (string) $row['supersedes_uid'],
        ];
    }

    /**
     * El estado del sello tal como está en la base: `sellada` sólo si hay token, y si no
     * `en_cola` con los intentos gastados. No hay tercer estado que la pantalla pueda pintar.
     *
     * @param array<string, mixed> $row
     * @return array{estado: string, folio: string|null, politica: string|null, selloUtc: string|null, intentos: int}
     */
    private static function sello(array $row): array
    {
        $sellada = (int) ($row['sealed'] ?? 0) === 1;
        $nullable = static fn (mixed $value): ?string => $value === null ? null : (string) $value;

        return [
            'estado' => $sellada ? 'sellada' : 'en_cola',
            'folio' => $nullable($row['folio'] ?? null),
            'politica' => $nullable($row['politica'] ?? null),
            'selloUtc' => $nullable($row['sello_utc'] ?? null),
            'intentos' => (int) ($row['intentos'] ?? 0),
        ];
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
        if ($row === false) {
            throw new InvalidArgumentException(sprintf('No hay ningún centro con el código «%s».', $code));
        }

        return [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'timezone' => (string) $row['timezone'],
        ];
    }

    /**
     * El único centro activo, si lo hay: con cero o con varios no se elige por nadie.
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
     * El día que se va a mirar. Vacío es «el de hoy en el calendario del centro», que es el
     * que la base usaría para una marca nueva. Se valida la forma y la fecha: un día que no
     * existe es un error del que pregunta, no una consulta vacía que parece «no hay marcas».
     */
    private static function diaPedido(string $dia, string $hoy): string
    {
        $dia = trim($dia);
        if ($dia === '') {
            return $hoy;
        }

        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $dia, $partes) !== 1
            || ! checkdate((int) $partes[2], (int) $partes[3], (int) $partes[1])
        ) {
            throw new InvalidArgumentException('El día pedido no existe: usa AAAA-MM-DD.');
        }

        return $dia;
    }

    /** ¿Hay un PSC de verdad configurado? Mismo criterio que `Estado`. */
    private static function pscConfigured(): bool
    {
        $url = getenv('OPENCLOCKIN_PSC_URL');

        return $url !== false && trim($url) !== '';
    }

    private static function defaultTimezone(): string
    {
        $configured = trim((string) getenv('OPENCLOCKIN_TIMEZONE'));
        if ($configured !== '' && in_array($configured, \DateTimeZone::listIdentifiers(), true)) {
            return $configured;
        }

        return Estado::DEFAULT_TIMEZONE;
    }
}
