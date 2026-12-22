<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;
use PDO;

/**
 * El documento del registro de jornada de la STPS (Disposición Cuarta, DOF 16/12/2026).
 *
 * No es el informe de horas: es el documento que se entrega a la autoridad y que tiene que
 * decir, por cada marca, **de dónde salió**. Por eso cada fila lleva `origen_registro`
 * (`en_linea` o `alternativo`) y, si fue alternativo, el desvío declarado del reloj, la hora
 * de captura y la de incorporación. Un registro alternativo no se presenta como uno en
 * línea: eso es exactamente lo que la Disposición Séptima, fracción VI pide poder acreditar.
 *
 * Lo que este documento **no** hace:
 *  · No inventa datos maestros. CURP, RFC y puesto no se capturan todavía (son otra pieza);
 *    si la instalación los declara por entorno, salen; si no, salen vacíos y se dice.
 *  · No calcula horas ordinarias/extraordinarias ni nómina. Eso es el informe y la nómina.
 *  · No relaja el alcance por rol: un trabajador sólo obtiene sus marcas.
 */
final class RegistroJornada
{
    public const CANON = 'openclockin/registro-jornada/v1';

    public const FUNDAMENTO = 'STPS · Disposiciones de carácter general que determinan el ámbito de aplicación y excepción del Registro Electrónico de la Jornada Laboral (DOF 16/12/2026) · Disposición Cuarta y Disposición Séptima, fracción VI';

    public const CABECERAS = [
        'fecha',
        'hora_utc',
        'hora_local',
        'tipo',
        'codigo_trabajador',
        'nombre',
        'centro',
        'origen',
        'origen_registro',
        'desvio_reloj_segundos',
        'capturado_en',
        'referencia_reloj',
        'incorporado_en',
    ];

    private const SQL = <<<'SQL'
        SELECT p.uid,
               w.code AS worker_code,
               w.full_name,
               s.code AS site_code,
               s.name AS site_name,
               to_char(p.shift_date, 'YYYY-MM-DD') AS fecha,
               to_char(p.occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS hora_utc,
               to_char(p.occurred_at AT TIME ZONE s.timezone, 'HH24:MI') AS hora_local,
               p.kind,
               p.origin,
               ae.event_uid,
               ae.source AS alternative_source,
               ae.terminal_code,
               ae.clock_offset_seconds,
               to_char(ae.captured_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS captured_at,
               to_char(ae.clock_reference_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS clock_reference_at,
               to_char(ae.incorporated_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') AS incorporated_at
          FROM punch p
          JOIN worker w ON w.uid = p.worker_id
          JOIN site s ON s.uid = p.site_id
          LEFT JOIN punch_correction c ON c.corrects_uid = p.uid
          LEFT JOIN alternative_event ae ON ae.punch_uid = p.uid
         WHERE c.uid IS NULL
           AND p.shift_date >= :desde
           AND p.shift_date <= :hasta
        SQL;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array{desde: string, hasta: string, preset: string, zona: string} $periodo
     * @return array<string, mixed>
     */
    public function documento(
        Actor $actor,
        array $periodo,
        string $siteCode = '',
        string $workerCode = '',
    ): array {
        $desde = $this->fecha((string) ($periodo['desde'] ?? ''), 'desde');
        $hasta = $this->fecha((string) ($periodo['hasta'] ?? ''), 'hasta');
        $siteCode = trim($siteCode);
        $workerCode = $this->alcance($actor, $workerCode);

        $sql = self::SQL;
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

        $registros = [];
        $alternativos = 0;
        $desvioMaximo = 0;
        foreach ($statement->fetchAll() as $row) {
            $alternativo = $row['event_uid'] !== null;
            if ($alternativo) {
                $alternativos++;
                $desvioMaximo = max($desvioMaximo, abs((int) $row['clock_offset_seconds']));
            }
            $registros[] = [
                'registro_uid' => (string) $row['uid'],
                'fecha' => (string) $row['fecha'],
                'hora_utc' => (string) $row['hora_utc'],
                'hora_local' => (string) $row['hora_local'],
                'tipo' => TipoMarca::tipoOf((string) $row['kind']),
                'codigo_trabajador' => (string) $row['worker_code'],
                'nombre' => (string) $row['full_name'],
                'centro' => (string) $row['site_code'],
                'origen' => (string) $row['origin'],
                'origen_registro' => $alternativo ? 'alternativo' : 'en_linea',
                'alternativo' => $alternativo,
                'fuente_alternativa' => $alternativo ? (string) $row['alternative_source'] : null,
                'terminal' => $alternativo ? (string) $row['terminal_code'] : null,
                'desvio_reloj_segundos' => $alternativo ? (int) $row['clock_offset_seconds'] : null,
                'capturado_en' => $alternativo ? (string) $row['captured_at'] : null,
                'referencia_reloj' => $alternativo && $row['clock_reference_at'] !== null
                    ? (string) $row['clock_reference_at']
                    : null,
                'incorporado_en' => $alternativo ? (string) $row['incorporated_at'] : null,
            ];
        }

        return [
            'canon' => self::CANON,
            'documento' => 'Registro electrónico de la jornada laboral',
            'fundamento' => self::FUNDAMENTO,
            'generado_en' => Instant::toCanonical(Instant::serverClock($this->pdo)['instant']),
            'periodo' => [
                'desde' => $desde,
                'hasta' => $hasta,
                'preset' => (string) ($periodo['preset'] ?? 'personalizado'),
                'zona' => (string) ($periodo['zona'] ?? 'UTC'),
            ],
            'centro' => $siteCode === '' ? null : $siteCode,
            'patron' => [
                'nombre' => self::entorno('OPENCLOCKIN_PATRON_NOMBRE'),
                'rfc' => self::entorno('OPENCLOCKIN_PATRON_RFC'),
                'registro_patronal' => self::entorno('OPENCLOCKIN_PATRON_REGISTRO'),
            ],
            'nota_datos_maestros' => 'CURP, RFC del patrón y puesto son datos maestros: este documento no los inventa. '
                . 'Si la instalación los declara (OPENCLOCKIN_PATRON_*), salen aquí; si no, el patrón los completa al entregar.',
            'nota_alternativos' => 'Un registro con origen_registro «alternativo» se capturó sin red o en un fichero de '
                . 'contingencia y se incorporó después conservando su hora original. desvio_reloj_segundos es el desvío '
                . 'declarado del reloj del terminal en el momento de la captura (positivo = adelantado); la hora del '
                . 'registro es la del último reloj de referencia sincronizado, no la de pared del terminal.',
            'registros' => $registros,
            'resumen' => [
                'registros' => count($registros),
                'alternativos' => $alternativos,
                'desvio_maximo_segundos' => $desvioMaximo,
            ],
        ];
    }

    /** @param array<string, mixed> $documento lo que devuelve `documento()` */
    public static function csv(array $documento): string
    {
        $lineas = [self::fila(self::CABECERAS)];
        foreach (is_array($documento['registros'] ?? null) ? $documento['registros'] : [] as $registro) {
            $lineas[] = self::fila([
                (string) $registro['fecha'],
                (string) $registro['hora_utc'],
                (string) $registro['hora_local'],
                (string) $registro['tipo'],
                (string) $registro['codigo_trabajador'],
                (string) $registro['nombre'],
                (string) $registro['centro'],
                (string) $registro['origen'],
                (string) $registro['origen_registro'],
                $registro['desvio_reloj_segundos'] === null ? '' : (string) $registro['desvio_reloj_segundos'],
                (string) ($registro['capturado_en'] ?? ''),
                (string) ($registro['referencia_reloj'] ?? ''),
                (string) ($registro['incorporado_en'] ?? ''),
            ]);
        }

        // UTF-8 con BOM y CRLF, como el CSV del informe: Excel en español lo abre sin asistente.
        return "\xEF\xBB\xBF" . implode("\r\n", $lineas) . "\r\n";
    }

    /**
     * El alcance por rol, en un solo sitio. Es la misma regla del informe: un trabajador no
     * puede pedir el registro de otra persona.
     */
    private function alcance(Actor $actor, string $workerCode): string
    {
        $workerCode = trim($workerCode);

        if ($workerCode !== '') {
            if (! $actor->mayReadPunchesOf($workerCode)) {
                throw AccessDenied::because(sprintf(
                    'La cuenta %s sólo puede exportar su propio registro.',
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

    private function fecha(string $value, string $campo): string
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        if (! $parsed instanceof DateTimeImmutable || $parsed->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException(sprintf('La fecha %s del registro no es un día AAAA-MM-DD: "%s"', $campo, $value));
        }

        return $value;
    }

    /** @param list<string> $valores */
    private static function fila(array $valores): string
    {
        return implode(';', array_map(
            static fn (string $valor): string => str_contains($valor, ';') || str_contains($valor, '"') || str_contains($valor, "\n")
                ? '"' . str_replace('"', '""', $valor) . '"'
                : $valor,
            $valores,
        ));
    }

    private static function entorno(string $nombre): ?string
    {
        $valor = getenv($nombre);

        return is_string($valor) && trim($valor) !== '' ? trim($valor) : null;
    }
}
