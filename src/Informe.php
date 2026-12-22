<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use PDO;

/**
 * Informe de horas por trabajador y periodo, con sus incidencias.
 *
 * Es la pieza que hace vendible el producto: sin informe, nadie paga por un checador. Y es
 * también donde una cifra equivocada hace más daño que no tener informe, así que el cálculo
 * es determinista y se puede contrastar a mano.
 *
 * ## Qué se cuenta
 *
 * Se leen las marcas **vigentes** del periodo (`shift_date` entre `desde` y `hasta`). Una
 * marca corregida no cuenta: cuenta la que la sustituye, que es la que lleva `supersedes_uid`.
 * El estado vigente es exactamente lo que deriva la vista `punch_status` (`is_corrected`;
 * `docs/EVIDENCE.md` §6). La condición se escribe sobre las tablas base —`punch` con un
 * `LEFT JOIN punch_correction` y `c.uid IS NULL`— porque el rol de la aplicación tiene
 * `SELECT` sobre esas tablas y no sobre la vista: pedir un `GRANT` nuevo obligaría a tocar el
 * empaquetado, que es de otra pieza.
 *
 * ## Cómo se calcula el tiempo trabajado
 *
 * Aritmética entera en microsegundos del instante UTC (`occurred_at`), nunca con el reloj del
 * proceso y nunca con fechas de PHP: las mismas marcas dan el mismo número, hoy y en 2031.
 *
 * Las reglas, que son las mismas que ya usa la pantalla de fichaje (`Estado::openStretch`) y
 * que se pueden seguir con un papel al lado:
 *
 *  1. Sólo `in` abre un tramo de trabajo y sólo `out` lo cierra. Los dos suman tiempo entre
 *     ellos.
 *  2. `meal_start`/`break_start` pausan el tramo y `meal_end`/`break_end` lo reanudan. El
 *     tiempo en pausa no cuenta.
 *  3. Un tramo que queda abierto al final del día **no suma nada** y sale como incidencia
 *     (`jornada_incompleta`): el producto no sabe cuándo se fue nadie, y suponerlo sería
 *     inventar horas.
 *  4. Una marca que cierra o reanuda algo que no está abierto tampoco suma: sale como
 *     `marca_faltante`. No se rellena el hueco.
 *  5. Un día del periodo sin ninguna marca vigente sale como `dia_sin_marca`. La v1 no
 *     conoce calendario laboral: los descansos semanales también aparecen, y quien lea el
 *     informe los descarta. Inventar un calendario sería peor que decirlo.
 *
 * ## Qué no hace
 *
 * No clasifica horas extra (ni «dobles» ni «triples», ni compara con la LFT): eso es una
 * afirmación jurídica y la define `compliance` para la v1.1. El informe muestra tiempo
 * trabajado e incidencias, nada más. Tampoco calcula nómina ni genera XLSX.
 *
 * ## Unidades
 *
 * Todo se acumula en microsegundos y se publica en segundos enteros (truncados, nunca
 * redondeados hacia arriba: no se regala tiempo). `HH:MM` se trunca a minutos y `horas` se
 * redondea a dos decimales (media al alza) para que el CSV sume como una hoja de cálculo.
 */
final class Informe
{
    /** Presets de periodo: la nómina mexicana es quincenal, así que hay tres. */
    public const PRESETS = ['semana', 'quincena', 'mes'];

    /** Sin fechas ni preset, el informe sale de la quincena en curso. */
    public const PRESET_POR_OMISION = 'quincena';

    /**
     * Tope de días de un periodo. Un año cubre cualquier reporte real y acota lo que una
     * sola petición puede recorrer: el informe enumera un día a día por trabajador.
     */
    public const MAX_DIAS = 366;

    public const INCIDENCIA_JORNADA_INCOMPLETA = 'jornada_incompleta';
    public const INCIDENCIA_MARCA_FALTANTE = 'marca_faltante';
    public const INCIDENCIA_DIA_SIN_MARCA = 'dia_sin_marca';

    public const INCIDENCIA_ETIQUETA = [
        self::INCIDENCIA_JORNADA_INCOMPLETA => 'jornada incompleta',
        self::INCIDENCIA_MARCA_FALTANTE => 'marca faltante',
        self::INCIDENCIA_DIA_SIN_MARCA => 'día sin marca',
    ];

    /**
     * Las marcas del periodo, ya sin las corregidas.
     *
     * `hora_local` se calcula en la base con la zona del centro y sirve sólo para pintar; la
     * aritmética usa `us`, que es el instante UTC exacto.
     */
    private const MARCAS_SQL = <<<'SQL'
        SELECT p.uid,
               w.code AS worker_code,
               w.full_name,
               s.code AS site_code,
               to_char(p.shift_date, 'YYYY-MM-DD') AS dia,
               p.kind,
               p.origin,
               alt.offset_seconds AS desfase_segundos,
               (EXTRACT(EPOCH FROM p.occurred_at) * 1000000)::bigint AS us,
               to_char(p.occurred_at AT TIME ZONE s.timezone, 'HH24:MI') AS hora_local
          FROM punch p
          JOIN worker w ON w.uid = p.worker_id
          JOIN site s ON s.uid = p.site_id
          LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
          LEFT JOIN punch_alternativo alt ON alt.punch_uid = p.uid
         WHERE c.uid IS NULL
           AND p.shift_date >= :desde
           AND p.shift_date <= :hasta
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Resuelve el periodo que se va a informar y lo devuelve explícito.
     *
     * Si viene `periodo` y es un preset, manda el preset (las fechas sueltas se ignoran: dos
     * fuentes de verdad para el mismo rango es cómo se acaba informando de lo que no se
     * pidió). Si no, mandan `desde` y `hasta`. El resultado siempre viaja con sus dos fechas
     * escritas, así que lo que se ve es lo que se consultó.
     *
     * @param string $hoy día de referencia del calendario en la zona del centro; por omisión
     *                    lo da PostgreSQL (`Instant::serverClock`). Existe para poder probar
     *                    los presets sin depender del día en que se ejecute la suite y para
     *                    reproducir un informe con otra fecha de referencia.
     * @return array{desde: string, hasta: string, preset: string, zona: string}
     */
    public function periodo(
        string $preset = '',
        string $desde = '',
        string $hasta = '',
        string $siteCode = '',
        ?string $hoy = null,
    ): array {
        $zona = $this->zona($siteCode);
        $preset = strtolower(trim($preset));
        $desde = trim($desde);
        $hasta = trim($hasta);

        if ($preset !== '') {
            if (! in_array($preset, self::PRESETS, true)) {
                throw new InvalidArgumentException(
                    'El periodo pedido no existe: usa semana, quincena, mes, o dos fechas.'
                );
            }

            [$inicio, $fin] = self::rangoDePreset($preset, $hoy ?? $this->hoy($zona));

            return ['desde' => $inicio, 'hasta' => $fin, 'preset' => $preset, 'zona' => $zona];
        }

        if ($desde === '' && $hasta === '') {
            [$inicio, $fin] = self::rangoDePreset(self::PRESET_POR_OMISION, $hoy ?? $this->hoy($zona));

            return [
                'desde' => $inicio,
                'hasta' => $fin,
                'preset' => self::PRESET_POR_OMISION,
                'zona' => $zona,
            ];
        }

        [$inicio, $fin] = self::rangoExplicito($desde, $hasta);

        return ['desde' => $inicio, 'hasta' => $fin, 'preset' => 'personalizado', 'zona' => $zona];
    }

    /**
     * Arma el informe: una fila por trabajador con sus días y sus incidencias.
     *
     * El periodo es el que devuelve `periodo()` —con sus dos fechas ya resueltas— y se vuelve
     * a validar aquí: una fecha de calendario inclusiva (`shift_date`), no un instante. Una
     * marca de las 23:30 del día 15 pertenece al 15.
     *
     * @param array{desde: string, hasta: string, preset: string, zona: string} $periodo
     * @return array{periodo: array{desde: string, hasta: string, preset: string, zona: string}, trabajadores: list<array<string, mixed>>, totales: array<string, int>}
     */
    public function build(
        Actor $actor,
        array $periodo,
        string $siteCode = '',
        string $workerCode = '',
    ): array {
        [$desde, $hasta] = self::rangoExplicito((string) $periodo['desde'], (string) $periodo['hasta']);
        $siteCode = trim($siteCode);
        $workerCode = $this->alcance($actor, $workerCode);
        $zona = $siteCode === '' ? (string) $periodo['zona'] : $this->zona($siteCode);

        $marcas = $this->marcas($desde, $hasta, $siteCode, $workerCode);
        $nombres = $this->nombres($marcas, $workerCode);

        $trabajadores = [];
        $totalSegundos = 0;
        $totalIncidencias = 0;
        $totalAlternativas = 0;

        foreach ($nombres as $code => $nombre) {
            $porDia = [];
            foreach ($marcas[$code] ?? [] as $marca) {
                $porDia[$marca['dia']][] = $marca;
            }

            $dias = [];
            $segundos = 0;
            $incidencias = 0;
            $alternativasDelTrabajador = 0;

            foreach (self::dias($desde, $hasta) as $dia) {
                if (! isset($porDia[$dia])) {
                    $dias[] = [
                        'dia' => $dia,
                        'centros' => '',
                        'entrada' => null,
                        'salida' => null,
                        'comida_minutos' => 0,
                        'pausa_minutos' => 0,
                        'segundos' => 0,
                        'hhmm' => self::hhmm(0),
                        'horas' => self::horas(0),
                        'incidencias' => [[
                            'tipo' => self::INCIDENCIA_DIA_SIN_MARCA,
                            'detalle' => 'sin ninguna marca vigente en el día',
                        ]],
                        'marcas_alternativas' => 0,
                        'desfase_alternativo_minutos' => null,
                        'alternativas_detalle' => [],
                    ];
                    $incidencias++;

                    continue;
                }

                $calculado = self::dia($porDia[$dia]);
                $alternativas = self::alternativas($porDia[$dia]);
                $segundos += $calculado['segundos'];
                $incidencias += count($calculado['incidencias']);

                $dias[] = [
                    'dia' => $dia,
                    'centros' => self::centros($porDia[$dia]),
                    'entrada' => $calculado['entrada'],
                    'salida' => $calculado['salida'],
                    'comida_minutos' => intdiv($calculado['comida_us'], 60000000),
                    'pausa_minutos' => intdiv($calculado['pausa_us'], 60000000),
                    'segundos' => $calculado['segundos'],
                    'hhmm' => self::hhmm($calculado['segundos']),
                    'horas' => self::horas($calculado['segundos']),
                    'incidencias' => $calculado['incidencias'],
                    'marcas_alternativas' => $alternativas['cuenta'],
                    'desfase_alternativo_minutos' => $alternativas['desfase_minutos'],
                    'alternativas_detalle' => $alternativas['detalle'],
                ];
                $alternativasDelTrabajador += $alternativas['cuenta'];
            }

            $conMarca = count(array_filter($dias, static fn (array $d): bool => $d['centros'] !== ''));

            $trabajadores[] = [
                'codigo' => $code,
                'nombre' => $nombre,
                'centros' => implode(', ', array_keys($this->centrosDe($marcas[$code] ?? []))),
                'dias_con_marca' => $conMarca,
                'dias_sin_marca' => count($dias) - $conMarca,
                'segundos' => $segundos,
                'hhmm' => self::hhmm($segundos),
                'horas' => self::horas($segundos),
                'incidencias' => $incidencias,
                'marcas_alternativas' => $alternativasDelTrabajador,
                'dias' => $dias,
            ];

            $totalSegundos += $segundos;
            $totalIncidencias += $incidencias;
            $totalAlternativas += $alternativasDelTrabajador;
        }

        return [
            'periodo' => [
                'desde' => $desde,
                'hasta' => $hasta,
                'preset' => (string) ($periodo['preset'] ?? 'personalizado'),
                'zona' => $zona,
            ],
            'trabajadores' => $trabajadores,
            'totales' => [
                'trabajadores' => count($trabajadores),
                'dias' => count(self::dias($desde, $hasta)),
                'incidencias' => $totalIncidencias,
                'segundos' => $totalSegundos,
                'marcas_alternativas' => $totalAlternativas,
            ],
        ];
    }

    /**
     * Qué parte de un día vino por el registro alternativo.
     *
     * No es un adorno: la Disposición Séptima fracción VI obliga a conservar la hora original y
     * a poder decir que esa marca se tomó sin red. El informe lo declara en la propia fila del
     * día (`marcas_alternativas`, `desfase_alternativo_minutos`) y con el detalle de cada marca,
     * para que quien lea el registro exportado no tenga que adivinar cuál es cuál.
     *
     * El desvío que se declara es el **conocido** del reloj del terminal; si no había referencia
     * de reloj, es `null` y el detalle dice «desvío desconocido» en vez de un cero que mentiría.
     *
     * @param list<array{kind: string, hora: string, origin: string, desfase_segundos: int|null}> $marcas
     * @return array{cuenta: int, desfase_minutos: int|null, detalle: list<string>}
     */
    private static function alternativas(array $marcas): array
    {
        $cuenta = 0;
        $peor = null;
        $detalle = [];

        foreach ($marcas as $marca) {
            if (($marca['origin'] ?? '') !== 'alternativo') {
                continue;
            }
            $cuenta++;
            $desfase = $marca['desfase_segundos'] ?? null;
            if ($desfase === null) {
                $detalle[] = sprintf('%s %s (alternativa, desvío desconocido)', $marca['hora'], $marca['kind']);

                continue;
            }
            $peor = $peor === null ? abs($desfase) : max($peor, abs($desfase));
            $detalle[] = sprintf(
                '%s %s (alternativa, reloj del terminal %s %s min)',
                $marca['hora'],
                $marca['kind'],
                $desfase > 0 ? 'adelantado' : 'atrasado',
                number_format(abs($desfase) / 60, 1, ',', ''),
            );
        }

        return [
            'cuenta' => $cuenta,
            'desfase_minutos' => $peor === null ? null : (int) round($peor / 60),
            'detalle' => $detalle,
        ];
    }

    /**
     * El CSV del informe, listo para descargar.
     *
     * Formato declarado (y probado): UTF-8 con BOM, separador `;`, decimales con coma,
     * fin de línea CRLF, comillas dobles cuando un campo las necesita, y una fila de
     * cabeceras en español. Se separa con `;` precisamente para que la coma pueda ser el
     * decimal y Excel en español abra las columnas sin asistente.
     *
     * Cada trabajador lleva sus filas de día (`tipo_fila=dia`) y, al final, una de totales
     * (`tipo_fila=total`) con la columna `dia` vacía: así la hoja se lee de arriba abajo y
     * el total se puede comprobar sumando la columna `horas`.
     *
     * @param array<string, mixed> $informe lo que devuelve `build()`
     */
    public static function csv(array $informe): string
    {
        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new \RuntimeException('No se pudo preparar el CSV del informe');
        }

        fwrite($stream, "\xEF\xBB\xBF");
        self::filaCsv($stream, self::CABECERAS);

        /** @var list<array<string, mixed>> $trabajadores */
        $trabajadores = $informe['trabajadores'] ?? [];

        foreach ($trabajadores as $trabajador) {
            foreach ($trabajador['dias'] as $dia) {
                self::filaCsv($stream, [
                    'dia',
                    (string) $trabajador['codigo'],
                    (string) $trabajador['nombre'],
                    (string) $dia['centros'],
                    (string) $dia['dia'],
                    (string) ($dia['entrada'] ?? ''),
                    (string) ($dia['salida'] ?? ''),
                    (string) $dia['comida_minutos'],
                    (string) $dia['pausa_minutos'],
                    (string) $dia['hhmm'],
                    (string) $dia['horas'],
                    self::incidenciasCsv($dia['incidencias']),
                    (string) $dia['marcas_alternativas'],
                    $dia['desfase_alternativo_minutos'] === null ? '' : (string) $dia['desfase_alternativo_minutos'],
                ]);
            }

            self::filaCsv($stream, [
                'total',
                (string) $trabajador['codigo'],
                (string) $trabajador['nombre'],
                (string) $trabajador['centros'],
                '',
                '',
                '',
                '',
                '',
                (string) $trabajador['hhmm'],
                (string) $trabajador['horas'],
                sprintf(
                    (int) $trabajador['incidencias'] === 1 ? '%d incidencia' : '%d incidencias',
                    $trabajador['incidencias'],
                ),
                (string) $trabajador['marcas_alternativas'],
                '',
            ]);
        }

        rewind($stream);
        $csv = (string) stream_get_contents($stream);
        fclose($stream);

        return $csv;
    }

    /** Las cabeceras del CSV, en español y en el orden en que salen las columnas. */
    public const CABECERAS = [
        'tipo_fila',
        'codigo_trabajador',
        'nombre',
        'centro',
        'dia',
        'entrada',
        'salida',
        'comida_minutos',
        'pausa_minutos',
        'trabajado_hhmm',
        'horas',
        'incidencias',
        'marcas_alternativas',
        'desfase_alternativo_minutos',
    ];

    /** Segundos → `HH:MM`, truncando a minutos. Es una duración, no una hora del día. */
    public static function hhmm(int $segundos): string
    {
        $segundos = max(0, $segundos);

        return intdiv($segundos, 3600) . ':' . sprintf('%02d', intdiv($segundos, 60) % 60);
    }

    /**
     * Segundos → horas con dos decimales y coma decimal, redondeando la media al alza.
     *
     * Se calcula con enteros (`segundos * 100 / 3600` y el medio añadido antes de dividir)
     * para que no dependa del redondeo de coma flotante ni del idioma del proceso.
     */
    public static function horas(int $segundos): string
    {
        $centesimas = intdiv(max(0, $segundos) * 100 + 1800, 3600);

        return sprintf('%d,%02d', intdiv($centesimas, 100), $centesimas % 100);
    }

    /**
     * ¿Puede esta cuenta ver las horas de ese código de trabajador? La regla no se repite
     * en la plantilla: quien no puede, recibe un 403 antes de que se consulte una sola fila.
     */
    private function alcance(Actor $actor, string $workerCode): string
    {
        $workerCode = trim($workerCode);

        if ($workerCode !== '') {
            if (! $actor->mayReadPunchesOf($workerCode)) {
                throw AccessDenied::because(sprintf(
                    'La cuenta %s sólo puede ver sus propias horas.',
                    $actor->code,
                ));
            }

            return $workerCode;
        }

        if ($actor->role->mayReadOthersPunches()) {
            return '';
        }

        if ($actor->workerCode === null) {
            throw new InvalidArgumentException('Esa cuenta no está enlazada a una persona que fiche.');
        }

        return $actor->workerCode;
    }

    /**
     * Las marcas vigentes del periodo, agrupadas por trabajador y ordenadas en el tiempo.
     *
     * @return array<string, list<array{dia: string, kind: string, us: int, hora: string, centro: string}>>
     */
    private function marcas(string $desde, string $hasta, string $siteCode, string $workerCode): array
    {
        $sql = self::MARCAS_SQL;
        $params = [':desde' => $desde, ':hasta' => $hasta];

        if ($workerCode !== '') {
            $sql .= ' AND w.code = :worker_code';
            $params[':worker_code'] = $workerCode;
        }
        if ($siteCode !== '') {
            $sql .= ' AND s.code = :site_code';
            $params[':site_code'] = $siteCode;
        }
        $sql .= ' ORDER BY w.code, p.shift_date, p.occurred_at, p.uid';

        $statement = $this->pdo->prepare($sql);
        $statement->execute($params);

        $marcas = [];
        foreach ($statement->fetchAll() as $row) {
            $marcas[(string) $row['worker_code']][] = [
                'dia' => (string) $row['dia'],
                'kind' => (string) $row['kind'],
                'us' => (int) $row['us'],
                'hora' => (string) $row['hora_local'],
                'centro' => (string) $row['site_code'],
                'origin' => (string) $row['origin'],
                'desfase_segundos' => $row['desfase_segundos'] === null ? null : (int) $row['desfase_segundos'],
            ];
        }

        return $marcas;
    }

    /**
     * Qué trabajadores entran en el informe: los que tienen alguna marca vigente en el
     * periodo y, si se pidió uno por código, ése aunque no tenga ninguna.
     *
     * No se listan todas las personas activas: un informe de horas no debe llenarse de ceros
     * de gente que quizá ni existe ya, y quien busca a alguien concreto lo pide por código y
     * ve sus días sin marca.
     *
     * @param array<string, list<array{dia: string, kind: string, us: int, hora: string, centro: string}>> $marcas
     * @return array<string, string> código => nombre
     */
    private function nombres(array $marcas, string $workerCode): array
    {
        $nombres = [];

        if ($marcas !== []) {
            $statement = $this->pdo->prepare(
                'SELECT code, full_name FROM worker WHERE code IN (' . self::marcadores(array_keys($marcas)) . ')'
            );
            $statement->execute(array_values(array_keys($marcas)));
            foreach ($statement->fetchAll() as $row) {
                $nombres[(string) $row['code']] = (string) $row['full_name'];
            }
        }

        if ($workerCode !== '' && ! isset($nombres[$workerCode])) {
            $statement = $this->pdo->prepare('SELECT code, full_name FROM worker WHERE code = :code');
            $statement->execute([':code' => $workerCode]);
            $row = $statement->fetch();
            if ($row !== false) {
                $nombres[(string) $row['code']] = (string) $row['full_name'];
            }
        }

        ksort($nombres);

        return $nombres;
    }

    /**
     * Un día de trabajo: el tiempo efectivo y las incidencias que aparecen al recorrer sus
     * marcas en orden.
     *
     * El recorrido es un autómata pequeño y explícito: o hay un tramo abierto o no lo hay, y
     * dentro del tramo o se cuenta o se está en una pausa. Cada marca mueve ese estado como
     * mucho una vez, así que el resultado se puede seguir con un papel al lado.
     *
     * @param list<array{dia: string, kind: string, us: int, hora: string, centro: string}> $marcas en orden cronológico
     * @return array{entrada: string|null, salida: string|null, comida_us: int, pausa_us: int, segundos: int, incidencias: list<array{tipo: string, detalle: string}>}
     */
    private static function dia(array $marcas): array
    {
        $abierto = false;
        $pausa = null; // null | 'meal' | 'break'
        $desde = 0;
        $trabajadoUs = 0;
        $comidaUs = 0;
        $pausaUs = 0;
        $entrada = null;
        $salida = null;
        $incidencias = [];

        foreach ($marcas as $marca) {
            $us = $marca['us'];
            $hora = $marca['hora'];

            switch ($marca['kind']) {
                case 'in':
                    if (! $abierto) {
                        $abierto = true;
                        $pausa = null;
                        $desde = $us;
                        $entrada ??= $hora;
                        break;
                    }
                    if ($pausa !== null) {
                        // La pausa se cierra con la entrada, no se rellena: no se sabe cuándo
                        // terminó la comida, sólo que terminó antes de esta marca.
                        $comidaUs += $pausa === 'meal' ? $us - $desde : 0;
                        $pausaUs += $pausa === 'break' ? $us - $desde : 0;
                        $incidencias[] = self::incidencia(
                            self::INCIDENCIA_MARCA_FALTANTE,
                            'entrada sin el fin de la ' . ($pausa === 'meal' ? 'comida' : 'pausa') . ' (' . $hora . ')',
                        );
                        $pausa = null;
                        $desde = $us;
                        break;
                    }
                    // Entrada con otra entrada abierta: el tramo anterior nunca se cerró, así
                    // que no se le atribuye tiempo. Cuenta desde aquí.
                    $incidencias[] = self::incidencia(
                        self::INCIDENCIA_JORNADA_INCOMPLETA,
                        'entrada sin salida antes de la entrada de las ' . $hora,
                    );
                    $desde = $us;
                    break;

                case 'out':
                    if ($abierto && $pausa === null) {
                        $trabajadoUs += $us - $desde;
                    } elseif ($abierto && $pausa !== null) {
                        $comidaUs += $pausa === 'meal' ? $us - $desde : 0;
                        $pausaUs += $pausa === 'break' ? $us - $desde : 0;
                        $incidencias[] = self::incidencia(
                            self::INCIDENCIA_MARCA_FALTANTE,
                            'salida sin el fin de la ' . ($pausa === 'meal' ? 'comida' : 'pausa') . ' (' . $hora . ')',
                        );
                    } else {
                        $incidencias[] = self::incidencia(
                            self::INCIDENCIA_MARCA_FALTANTE,
                            'salida sin entrada (' . $hora . ')',
                        );
                    }
                    $abierto = false;
                    $pausa = null;
                    $salida = $hora;
                    break;

                case 'meal_start':
                case 'break_start':
                    $clase = $marca['kind'] === 'meal_start' ? 'meal' : 'break';
                    $nombre = $clase === 'meal' ? 'comida' : 'pausa';
                    if ($abierto && $pausa === null) {
                        $trabajadoUs += $us - $desde;
                        $pausa = $clase;
                        $desde = $us;
                        break;
                    }
                    if ($abierto && $pausa !== null) {
                        $comidaUs += $pausa === 'meal' ? $us - $desde : 0;
                        $pausaUs += $pausa === 'break' ? $us - $desde : 0;
                        $incidencias[] = self::incidencia(
                            self::INCIDENCIA_MARCA_FALTANTE,
                            'inicio de ' . $nombre . ' sin el fin de la anterior (' . $hora . ')',
                        );
                        $pausa = $clase;
                        $desde = $us;
                        break;
                    }
                    $incidencias[] = self::incidencia(
                        self::INCIDENCIA_MARCA_FALTANTE,
                        'inicio de ' . $nombre . ' sin turno abierto (' . $hora . ')',
                    );
                    break;

                case 'meal_end':
                case 'break_end':
                    $clase = $marca['kind'] === 'meal_end' ? 'meal' : 'break';
                    $nombre = $clase === 'meal' ? 'comida' : 'pausa';
                    if ($abierto && $pausa === $clase) {
                        $comidaUs += $clase === 'meal' ? $us - $desde : 0;
                        $pausaUs += $clase === 'break' ? $us - $desde : 0;
                        $pausa = null;
                        $desde = $us;
                        break;
                    }
                    $incidencias[] = self::incidencia(
                        self::INCIDENCIA_MARCA_FALTANTE,
                        'fin de ' . $nombre . ' sin su inicio (' . $hora . ')',
                    );
                    break;
            }
        }

        if ($abierto) {
            // Nada de «hasta ahora»: el día no se cerró y no se sabe cuándo se fue nadie.
            if ($pausa !== null) {
                $incidencias[] = self::incidencia(
                    self::INCIDENCIA_MARCA_FALTANTE,
                    $pausa === 'meal' ? 'comida sin fin' : 'pausa sin fin',
                );
            }
            $incidencias[] = self::incidencia(
                self::INCIDENCIA_JORNADA_INCOMPLETA,
                'entrada sin salida',
            );
        }

        return [
            'entrada' => $entrada,
            'salida' => $salida,
            'comida_us' => $comidaUs,
            'pausa_us' => $pausaUs,
            'segundos' => intdiv(max(0, $trabajadoUs), 1000000),
            'incidencias' => $incidencias,
        ];
    }

    /** @return array{tipo: string, detalle: string} */
    private static function incidencia(string $tipo, string $detalle): array
    {
        return ['tipo' => $tipo, 'detalle' => $detalle];
    }

    /**
     * Los centros del día, ordenados por código. Si alguien fichó en dos centros el mismo
     * día, la fila trae los dos: esconder uno cambiaría a quién se le cobra la hora.
     *
     * @param list<array{dia: string, kind: string, us: int, hora: string, centro: string}> $marcas
     * @return array<string, true>
     */
    private function centrosDe(array $marcas): array
    {
        $centros = [];
        foreach ($marcas as $marca) {
            $centros[$marca['centro']] = true;
        }
        ksort($centros);

        return $centros;
    }

    /** @param list<array{dia: string, kind: string, us: int, hora: string, centro: string}> $marcas */
    private static function centros(array $marcas): string
    {
        $centros = [];
        foreach ($marcas as $marca) {
            $centros[$marca['centro']] = true;
        }
        ksort($centros);

        return implode(', ', array_keys($centros));
    }

    /**
     * Los días del periodo, uno a uno y en orden. Se compara como texto `YYYY-MM-DD`, que es
     * como los devuelve la base y como los pide el filtro: sin zonas horarias de por medio.
     *
     * @return list<string>
     */
    public static function dias(string $desde, string $hasta): array
    {
        $inicio = new DateTimeImmutable($desde . 'T00:00:00Z');
        $fin = new DateTimeImmutable($hasta . 'T00:00:00Z');

        $dias = [];
        for ($dia = $inicio; $dia <= $fin; $dia = $dia->modify('+1 day')) {
            $dias[] = $dia->format('Y-m-d');
        }

        return $dias;
    }

    /**
     * Valida un rango explícito de fechas y lo devuelve normalizado.
     *
     * @return array{string, string}
     */
    private static function rangoExplicito(string $desde, string $hasta): array
    {
        $desde = self::fecha($desde, 'desde');
        $hasta = self::fecha($hasta, 'hasta');

        if ($desde > $hasta) {
            throw new InvalidArgumentException('El periodo no es válido: «desde» no puede ser posterior a «hasta».');
        }

        $dias = (int) (new DateTimeImmutable($desde . 'T00:00:00Z'))
            ->diff(new DateTimeImmutable($hasta . 'T00:00:00Z'))
            ->days + 1;

        if ($dias > self::MAX_DIAS) {
            throw new InvalidArgumentException(sprintf(
                'El periodo no es válido: %d días. El máximo de un informe es %d.',
                $dias,
                self::MAX_DIAS,
            ));
        }

        return [$desde, $hasta];
    }

    /** Acepta `YYYY-MM-DD` y nada más: una fecha inventada no se redondea al día siguiente. */
    private static function fecha(string $valor, string $campo): string
    {
        $valor = trim($valor);
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $valor);

        if ($parsed === false || $parsed->format('Y-m-d') !== $valor) {
            throw new InvalidArgumentException(sprintf(
                'El periodo no es válido: «%s» tiene que ser una fecha AAAA-MM-DD.',
                $campo,
            ));
        }

        return $valor;
    }

    /**
     * El rango de un preset, a partir del día de referencia.
     *
     * `semana` es de lunes a domingo (la semana ISO); `quincena`, del 1 al 15 y del 16 al
     * último del mes (el ciclo de nómina mexicano); `mes`, el mes completo.
     *
     * @return array{string, string}
     */
    private static function rangoDePreset(string $preset, string $hoy): array
    {
        $hoy = self::fecha($hoy, 'hoy');
        $dia = new DateTimeImmutable($hoy . 'T00:00:00Z');
        $primero = $dia->modify('first day of this month');

        switch ($preset) {
            case 'semana':
                $lunes = $dia->modify('-' . ((int) $dia->format('N') - 1) . ' days');

                return [$lunes->format('Y-m-d'), $lunes->modify('+6 days')->format('Y-m-d')];

            case 'quincena':
                if ((int) $dia->format('j') <= 15) {
                    return [$primero->format('Y-m-d'), $primero->modify('+14 days')->format('Y-m-d')];
                }

                return [
                    $primero->modify('+15 days')->format('Y-m-d'),
                    $primero->modify('last day of this month')->format('Y-m-d'),
                ];

            default:
                return [
                    $primero->format('Y-m-d'),
                    $primero->modify('last day of this month')->format('Y-m-d'),
                ];
        }
    }

    /** El día de hoy en la zona del centro, según PostgreSQL (no según PHP). */
    private function hoy(string $zona): string
    {
        return Instant::serverClock($this->pdo, $zona)['day'];
    }

    /**
     * La zona horaria con la que se calculan los presets y se pintan las horas.
     *
     * Si el filtro nombra un centro, la suya; si no, la de la instalación
     * (`OPENCLOCKIN_TIMEZONE`). Con varios centros y sin filtro no hay una sola verdad, así
     * que se usa la de la instalación y se dice en la pantalla.
     */
    private function zona(string $siteCode): string
    {
        $code = trim($siteCode);

        if ($code === '') {
            return self::zonaPorOmision();
        }

        $statement = $this->pdo->prepare('SELECT timezone FROM site WHERE code = :code');
        $statement->execute([':code' => $code]);
        $zona = $statement->fetchColumn();

        if ($zona === false) {
            throw new InvalidArgumentException('El centro indicado no existe.');
        }

        return (string) $zona;
    }

    private static function zonaPorOmision(): string
    {
        $configurada = trim((string) getenv('OPENCLOCKIN_TIMEZONE'));
        if ($configurada !== '' && in_array($configurada, DateTimeZone::listIdentifiers(), true)) {
            return $configurada;
        }

        return Estado::DEFAULT_TIMEZONE;
    }

    /** Marcadores `$1, $2…` para un `IN` con nombre — PostgreSQL admite `?` pero el resto usa `:nombre`. */
    private static function marcadores(array $valores): string
    {
        return implode(', ', array_fill(0, count($valores), '?'));
    }

    /**
     * Una fila del CSV. `fputcsv` con separador `;`, comillas dobles, sin carácter de escape
     * (el escape se come las comillas) y fin de línea CRLF.
     *
     * @param resource $stream
     * @param list<string> $campos
     */
    private static function filaCsv($stream, array $campos): void
    {
        fputcsv($stream, $campos, ';', '"', '', "\r\n");
    }

    /**
     * @param list<array{tipo: string, detalle: string}> $incidencias
     */
    private static function incidenciasCsv(array $incidencias): string
    {
        $partes = [];
        foreach ($incidencias as $incidencia) {
            $etiqueta = self::INCIDENCIA_ETIQUETA[$incidencia['tipo']] ?? $incidencia['tipo'];
            $partes[] = $etiqueta . ': ' . $incidencia['detalle'];
        }

        return implode(' | ', $partes);
    }
}
