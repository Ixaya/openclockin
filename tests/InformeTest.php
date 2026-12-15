<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use InvalidArgumentException;
use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\Informe;
use OpenClockIn\Ledger;
use OpenClockIn\PunchRecord;
use OpenClockIn\Role;

/**
 * El informe de horas y sus incidencias.
 *
 * Los números de este fichero están escritos a mano, no recalculados por el código: 09:00 a
 * 14:00 y 15:00 a 18:00 son ocho horas porque son ocho horas. Si un día el informe empieza a
 * decir otra cosa, la prueba se pone roja.
 *
 * Los datos son sintéticos: EMP-001 «Trabajadora de Prueba» en MTY-01 (America/Monterrey,
 * UTC-6 en diciembre). Los instantes van en UTC, que es como los guarda el libro, y las horas
 * que se afirman son las locales del centro, que es como se leen en el informe.
 */
final class InformeTest extends LedgerTestCase
{
    private const ZONA = 'MTY-01';

    public function testTheHoursOfThePeriodAreTheOnesComputedByHand(): void
    {
        // Día 1: 09:00-14:00 y 15:00-18:00 con una hora de comida ⇒ 8 h.
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('meal_start', '2026-12-01T20:00:00.000000Z', '2026-12-01');
        $this->marca('meal_end', '2026-12-01T21:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        // Día 2: 09:00-13:00 ⇒ 4 h.
        $this->marca('in', '2026-12-02T15:00:00.000000Z', '2026-12-02');
        $this->marca('out', '2026-12-02T19:00:00.000000Z', '2026-12-02');

        // Día 3: entrada a las 09:00 y nada más ⇒ 0 h y una incidencia.
        $this->marca('in', '2026-12-03T15:00:00.000000Z', '2026-12-03');

        $informe = $this->informe('2026-12-01', '2026-12-03');

        self::assertCount(1, $informe['trabajadores']);
        $trabajador = $informe['trabajadores'][0];
        self::assertSame('EMP-001', $trabajador['codigo']);
        self::assertSame('Trabajadora de Prueba', $trabajador['nombre']);
        self::assertSame('MTY-01', $trabajador['centros']);

        // 8 h + 4 h + 0 h = 12 h = 43 200 s.
        self::assertSame(43200, $trabajador['segundos'], '8 + 4 + 0 horas, hechas a mano');
        self::assertSame('12:00', $trabajador['hhmm']);
        self::assertSame('12,00', $trabajador['horas']);

        self::assertSame(28800, $trabajador['dias'][0]['segundos'], '5 h + 3 h');
        self::assertSame('09:00', $trabajador['dias'][0]['entrada'], 'las horas se leen en la zona del centro');
        self::assertSame('18:00', $trabajador['dias'][0]['salida']);
        self::assertSame(60, $trabajador['dias'][0]['comida_minutos']);
        self::assertSame('8:00', $trabajador['dias'][0]['hhmm']);
        self::assertSame([], $trabajador['dias'][0]['incidencias'], 'un día completo no tiene incidencias');

        self::assertSame(14400, $trabajador['dias'][1]['segundos']);
        self::assertSame('4:00', $trabajador['dias'][1]['hhmm']);

        self::assertSame(3, $trabajador['dias_con_marca'], 'los tres días del periodo tienen alguna marca');
        self::assertSame(0, $trabajador['dias_sin_marca']);
    }

    public function testADayWithAnEntryAndNoExitIsAnIncidenceAndInventsNoHours(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');

        $informe = $this->informe('2026-12-01', '2026-12-01');
        $dia = $informe['trabajadores'][0]['dias'][0];

        self::assertSame(0, $dia['segundos'], 'sin salida no se sabe cuándo se fue: no se inventa');
        self::assertSame('0:00', $dia['hhmm']);
        self::assertSame('0,00', $dia['horas']);
        self::assertSame('09:00', $dia['entrada']);
        self::assertNull($dia['salida']);
        self::assertCount(1, $dia['incidencias']);
        self::assertSame(Informe::INCIDENCIA_JORNADA_INCOMPLETA, $dia['incidencias'][0]['tipo']);
        self::assertSame('entrada sin salida', $dia['incidencias'][0]['detalle']);
    }

    public function testABreakIsSubtractedFromTheWorkedTime(): void
    {
        // Día 4: 08:00-10:00 y 10:15-17:00 con un cuarto de hora de pausa ⇒ 8 h 45 min.
        $this->marca('in', '2026-12-04T14:00:00.000000Z', '2026-12-04');
        $this->marca('break_start', '2026-12-04T16:00:00.000000Z', '2026-12-04');
        $this->marca('break_end', '2026-12-04T16:15:00.000000Z', '2026-12-04');
        $this->marca('out', '2026-12-04T23:00:00.000000Z', '2026-12-04');

        $dia = $this->informe('2026-12-04', '2026-12-04')['trabajadores'][0]['dias'][0];

        self::assertSame(31500, $dia['segundos'], '2 h + 6 h 45 min = 8 h 45 min = 31 500 s');
        self::assertSame('8:45', $dia['hhmm']);
        self::assertSame('8,75', $dia['horas']);
        self::assertSame(15, $dia['pausa_minutos']);
        self::assertSame(0, $dia['comida_minutos']);
        self::assertSame([], $dia['incidencias']);
    }

    public function testACorrectedMarkCountsOnceAndTheCorrectedOneDoesNot(): void
    {
        // La persona fichó entrada a las 09:00 y salida a las 18:00: 9 h.
        $original = $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        self::assertSame(32400, $this->informe('2026-12-01', '2026-12-01')['trabajadores'][0]['segundos']);

        // Un supervisor corrige la entrada: la de las 09:00 era en realidad de las 09:30.
        $nueva = $this->newUid();
        (new Ledger($this->database->pdo()))->correctPunch(
            new PunchRecord(
                $nueva,
                'EMP-001',
                self::ZONA,
                '2026-12-01',
                'in',
                $this->instant('2026-12-01T15:30:00.000000Z'),
                'web',
                $original,
            ),
            $this->newUid(),
            'supervisora@ixaya.test',
            'La persona llegó treinta minutos después de lo que marcó el terminal',
            $this->instant('2026-12-02T18:00:00.000000Z'),
        );

        $informe = $this->informe('2026-12-01', '2026-12-01');
        $trabajador = $informe['trabajadores'][0];

        // 09:30 a 18:00 son 8 h 30 min = 30 600 s. La marca corregida ya no cuenta.
        self::assertSame(30600, $trabajador['segundos'], 'cuenta la marca vigente, no la original');
        self::assertSame('8:30', $trabajador['dias'][0]['hhmm']);
        self::assertSame('09:30', $trabajador['dias'][0]['entrada']);
        self::assertSame('18:00', $trabajador['dias'][0]['salida']);
    }

    public function testADayWithoutMarksIsAnIncidence(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01');

        $trabajador = $this->informe('2026-12-01', '2026-12-03')['trabajadores'][0];

        self::assertSame(3, $trabajador['dias_con_marca'] + $trabajador['dias_sin_marca']);
        self::assertSame(2, $trabajador['dias_sin_marca'], 'el 2 y el 3 no tienen ninguna marca');
        self::assertSame(
            Informe::INCIDENCIA_DIA_SIN_MARCA,
            $trabajador['dias'][1]['incidencias'][0]['tipo'],
        );
        self::assertSame(
            Informe::INCIDENCIA_DIA_SIN_MARCA,
            $trabajador['dias'][2]['incidencias'][0]['tipo'],
        );
        self::assertSame(2, $trabajador['incidencias'], 'las dos incidencias son días sin marca');
        self::assertSame(14400, $trabajador['segundos']);
    }

    public function testAMarkThatClosesNothingIsAMissingMark(): void
    {
        // Fin de comida sin su inicio y salida sin entrada: dos marcas faltantes, cero horas.
        $this->marca('meal_end', '2026-12-01T21:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        $dia = $this->informe('2026-12-01', '2026-12-01')['trabajadores'][0]['dias'][0];

        self::assertSame(0, $dia['segundos']);
        self::assertCount(2, $dia['incidencias']);
        self::assertSame(Informe::INCIDENCIA_MARCA_FALTANTE, $dia['incidencias'][0]['tipo']);
        self::assertSame(Informe::INCIDENCIA_MARCA_FALTANTE, $dia['incidencias'][1]['tipo']);
        self::assertStringContainsString('fin de comida sin su inicio', $dia['incidencias'][0]['detalle']);
        self::assertStringContainsString('salida sin entrada', $dia['incidencias'][1]['detalle']);
    }

    public function testTheSameMarksGiveTheSameNumbersTwice(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.123456Z', '2026-12-01');
        $this->marca('out', '2026-12-01T15:30:00.654321Z', '2026-12-01');

        $primera = $this->informe('2026-12-01', '2026-12-01');
        $segunda = $this->informe('2026-12-01', '2026-12-01');

        self::assertEquals($primera, $segunda);
        self::assertSame(1800, $primera['trabajadores'][0]['segundos']);
        self::assertSame('0:30', $primera['trabajadores'][0]['hhmm']);
    }

    public function testThePeriodFiltersBySiteAndByWorker(): void
    {
        $this->seedSecondWorker('EMP-002');
        $this->database->pdo()
            ->prepare('INSERT INTO site (code, name, timezone) VALUES (:code, :name, :tz)')
            ->execute([':code' => 'CDMX-01', ':name' => 'Sucursal Centro de Prueba', ':tz' => 'America/Mexico_City']);

        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01');
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01', 'EMP-002', 'CDMX-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01', 'EMP-002', 'CDMX-01');

        // Sin filtros: los dos trabajadores, cada uno con sus horas.
        $todos = $this->informe('2026-12-01', '2026-12-01');
        self::assertCount(2, $todos['trabajadores']);
        self::assertSame(14400, $todos['trabajadores'][0]['segundos'], 'EMP-001: 09:00 a 13:00');
        self::assertSame(32400, $todos['trabajadores'][1]['segundos'], 'EMP-002: 09:00 a 18:00');
        self::assertSame(46800, $todos['totales']['segundos']);

        // Filtro por centro: sólo MTY-01.
        $porCentro = $this->informeDesde('2026-12-01', '2026-12-01', self::ZONA);
        self::assertCount(1, $porCentro['trabajadores']);
        self::assertSame('EMP-001', $porCentro['trabajadores'][0]['codigo']);

        // Filtro por trabajador: sólo EMP-002.
        $porPersona = $this->informeDesde('2026-12-01', '2026-12-01', '', 'EMP-002');
        self::assertCount(1, $porPersona['trabajadores']);
        self::assertSame('EMP-002', $porPersona['trabajadores'][0]['codigo']);
        self::assertSame('CDMX-01', $porPersona['trabajadores'][0]['centros']);
    }

    public function testAWorkerCodeThatIsNotInTheDatabaseIsADataError(): void
    {
        // «NO-EXISTE» no es una persona sin marcas: es un código que nadie tiene. Contestar
        // «cero horas» se lee como «no trabajó», y no es eso lo que se preguntó.
        $informe = new Informe($this->database->pdo());
        $periodo = $informe->periodo('', '2026-12-01', '2026-12-01', self::ZONA, '2026-12-15');

        try {
            $informe->build($this->actor(), $periodo, '', 'NO-EXISTE');
            self::fail('Un código que no está en la base se informó como si fuera una persona sin marcas');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('NO-EXISTE', $e->getMessage(), 'el detalle dice qué código se pidió');
        }
    }

    public function testARealWorkerWithoutMarksInThePeriodStillHasTheirRow(): void
    {
        $this->seedSecondWorker('EMP-002');
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01');

        // EMP-002 existe y no fichó ese día: sigue siendo el informe de una persona, con su
        // fila y su día sin marca. La existencia no se confunde con la actividad.
        $informe = $this->informe('2026-12-01', '2026-12-01', 'EMP-002');

        self::assertCount(1, $informe['trabajadores'], 'la persona existe aunque no tenga marcas');
        $trabajador = $informe['trabajadores'][0];
        self::assertSame('EMP-002', $trabajador['codigo']);
        self::assertSame('Segunda Persona de Prueba', $trabajador['nombre']);
        self::assertSame(1, $trabajador['dias_sin_marca']);
        self::assertSame(0, $trabajador['dias_con_marca']);
        self::assertSame(0, $trabajador['segundos']);
        self::assertSame(Informe::INCIDENCIA_DIA_SIN_MARCA, $trabajador['dias'][0]['incidencias'][0]['tipo']);
    }

    public function testAWorkerCannotAskForAnotherWorkersHours(): void
    {
        $this->seedSecondWorker('EMP-002');

        $this->expectException(AccessDenied::class);

        $informe = new Informe($this->database->pdo());
        $periodo = $informe->periodo('', '2026-12-01', '2026-12-01', self::ZONA, '2026-12-15');
        $informe->build($this->actor(Role::Worker), $periodo, '', 'EMP-002');
    }

    public function testAWorkerWithoutFilterOnlySeesTheirOwnHours(): void
    {
        $this->seedSecondWorker('EMP-002');
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01', 'EMP-002');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01', 'EMP-002');

        $informe = new Informe($this->database->pdo());
        $periodo = $informe->periodo('', '2026-12-01', '2026-12-01', self::ZONA, '2026-12-15');
        $resultado = $informe->build($this->actor(Role::Worker), $periodo);

        self::assertCount(1, $resultado['trabajadores'], 'sólo la persona de la cuenta');
        self::assertSame('EMP-001', $resultado['trabajadores'][0]['codigo']);
        self::assertSame(0, $resultado['trabajadores'][0]['segundos'], 'no fichó: no hay horas');
        self::assertSame(0, $resultado['totales']['segundos']);
    }

    public function testThePresetsOfPeriodAreTheCalendarOnes(): void
    {
        $informe = new Informe($this->database->pdo());

        // 2026-12-15 es martes.
        self::assertSame(
            ['desde' => '2026-12-14', 'hasta' => '2026-12-20', 'preset' => 'semana', 'zona' => 'America/Monterrey'],
            $informe->periodo('semana', '', '', self::ZONA, '2026-12-15'),
            'la semana va de lunes a domingo',
        );
        self::assertSame(
            ['desde' => '2026-12-01', 'hasta' => '2026-12-15', 'preset' => 'quincena', 'zona' => 'America/Monterrey'],
            $informe->periodo('quincena', '', '', self::ZONA, '2026-12-15'),
        );
        self::assertSame(
            ['desde' => '2026-12-16', 'hasta' => '2026-12-31', 'preset' => 'quincena', 'zona' => 'America/Monterrey'],
            $informe->periodo('quincena', '', '', self::ZONA, '2026-12-20'),
            'pasado el 15, la quincena es del 16 al último del mes',
        );
        self::assertSame(
            ['desde' => '2026-12-01', 'hasta' => '2026-12-31', 'preset' => 'mes', 'zona' => 'America/Monterrey'],
            $informe->periodo('mes', '', '', self::ZONA, '2026-12-15'),
        );
        self::assertSame(
            ['desde' => '2026-02-01', 'hasta' => '2026-02-28', 'preset' => 'mes', 'zona' => 'America/Monterrey'],
            $informe->periodo('mes', '', '', self::ZONA, '2026-02-11'),
            'febrero de 2026 no es bisiesto',
        );

        // Sin nada, la quincena en curso (la nómina habitual en México).
        self::assertSame('quincena', $informe->periodo('', '', '', self::ZONA, '2026-12-03')['preset']);
        self::assertSame('2026-12-01', $informe->periodo('', '', '', self::ZONA, '2026-12-03')['desde']);

        // Con fechas y sin preset, mandan las fechas.
        $libre = $informe->periodo('', '2026-11-16', '2026-11-30', self::ZONA, '2026-12-03');
        self::assertSame('2026-11-16', $libre['desde']);
        self::assertSame('2026-11-30', $libre['hasta']);
        self::assertSame('personalizado', $libre['preset']);
    }

    public function testThePeriodRefusesDatesThatAreNotADate(): void
    {
        $informe = new Informe($this->database->pdo());

        foreach ([
            ['2026-12-31', '2026-12-01'],
            ['2026-02-30', '2026-03-01'],
            ['2026-12-01', '2028-12-01'],
            ['2026-12-01', ''],
        ] as $caso) {
            try {
                $informe->periodo('', $caso[0], $caso[1], self::ZONA, '2026-12-15');
                self::fail('Se aceptó un periodo imposible: ' . implode(' .. ', $caso));
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('periodo', $e->getMessage());
            }
        }

        try {
            $informe->periodo('trimestre', '', '', self::ZONA, '2026-12-15');
            self::fail('Se aceptó un preset que no existe');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('semana, quincena, mes', $e->getMessage());
        }
    }

    public function testTheCsvDeclaresItsFormatAndKeepsSpanishHeaders(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        $csv = Informe::csv($this->informe('2026-12-01', '2026-12-01'));

        self::assertStringStartsWith("\xEF\xBB\xBF", $csv, 'UTF-8 con BOM: Excel sin asistente');
        $lineas = explode("\r\n", $csv);
        self::assertSame(
            "\xEF\xBB\xBFtipo_fila;codigo_trabajador;nombre;centro;dia;entrada;salida;comida_minutos;pausa_minutos;trabajado_hhmm;horas;incidencias",
            $lineas[0],
            'cabeceras en español, separadas por punto y coma',
        );
        self::assertSame(
            'dia;EMP-001;"Trabajadora de Prueba";MTY-01;2026-12-01;09:00;18:00;0;0;9:00;9,00;',
            $lineas[1],
            'decimales con coma, horas locales del centro y comillas donde el campo lleva espacios',
        );
        self::assertSame(
            'total;EMP-001;"Trabajadora de Prueba";MTY-01;;;;;;9:00;9,00;"0 incidencias"',
            $lineas[2],
        );
    }

    /** @return array<string, mixed> */
    private function informe(string $desde, string $hasta, string $workerCode = ''): array
    {
        return $this->informeDesde($desde, $hasta, '', $workerCode);
    }

    /** @return array<string, mixed> */
    private function informeDesde(string $desde, string $hasta, string $centro = '', string $workerCode = ''): array
    {
        $informe = new Informe($this->database->pdo());
        $periodo = $informe->periodo('', $desde, $hasta, $centro === '' ? self::ZONA : $centro, '2026-12-15');

        return $informe->build($this->actor(), $periodo, $centro, $workerCode);
    }

    /** Guarda una marca como la guardaría quien ficha: por el libro. */
    private function marca(
        string $kind,
        string $occurredAt,
        string $shiftDate,
        string $workerCode = 'EMP-001',
        string $siteCode = self::ZONA,
    ): string {
        $uid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch(new PunchRecord(
            $uid,
            $workerCode,
            $siteCode,
            $shiftDate,
            $kind,
            $this->instant($occurredAt),
            'web',
        ));

        return $uid;
    }

    private function seedSecondWorker(string $code): void
    {
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => $code, ':name' => 'Segunda Persona de Prueba']);
    }

    private function actor(Role $role = Role::Supervisor): Actor
    {
        return new Actor('00000000-0000-4000-8000-000000000001', 'supervisora@ixaya.test', $role, 'EMP-001');
    }
}
