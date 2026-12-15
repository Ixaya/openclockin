<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use InvalidArgumentException;
use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\Informe;
use OpenClockIn\Ledger;
use OpenClockIn\Portal;
use OpenClockIn\PunchRecord;
use OpenClockIn\Role;
use OpenClockIn\Seal\SealQueue;
use OpenClockIn\SealRecord;
use OpenClockIn\Tests\Support\TimestampFixture;

/**
 * El portal administrativo: quién está fichado, qué marcas hay y cómo va cada sello.
 *
 * Los datos son sintéticos y las horas están escritas a mano: MTY-01 es America/Monterrey
 * (UTC−6 en diciembre), así que las 15:00 UTC son las 09:00 del centro. Si el portal empieza
 * a decir otra hora, la prueba se pone roja.
 *
 * Lo que se comprueba aquí y no en la pantalla: que el portal **no cuenta horas** (eso es del
 * informe) y que una marca corregida no aparece dos veces en la lista de nadie.
 */
final class PortalTest extends LedgerTestCase
{
    private const ZONA = 'MTY-01';

    public function testAnOpenShiftIsInShiftAndEverybodyElseIsOut(): void
    {
        $this->segundaPersona('EMP-002', 'Trabajador de Prueba');
        $this->marca('in', '2026-12-13T15:03:00.000000Z', '2026-12-13'); // 09:03 en el centro

        $portal = $this->portal('2026-12-13');
        $porCodigo = $this->porCodigo($portal);

        self::assertSame('2026-12-13', $portal['dia']);
        self::assertSame('MTY-01', $portal['centro']['id'] ?? null);
        self::assertSame('America/Monterrey', $portal['servidor']['zona']);

        self::assertSame('en_turno', $porCodigo['EMP-001']['estado']);
        self::assertSame('09:03', $porCodigo['EMP-001']['entrada']);
        self::assertNull($porCodigo['EMP-001']['salida'], 'sin salida no hay salida que enseñar');
        self::assertTrue($porCodigo['EMP-001']['enCurso']);

        self::assertSame('sin_turno', $porCodigo['EMP-002']['estado']);
        self::assertNull($porCodigo['EMP-002']['entrada']);
        self::assertNull($porCodigo['EMP-002']['ultima'], 'nunca ha fichado: no hay última marca');
        self::assertSame([], $porCodigo['EMP-002']['marcas']);

        self::assertSame(
            ['trabajadores' => 2, 'enTurno' => 1, 'sinTurno' => 1, 'marcas' => 1],
            $portal['totales'],
        );
    }

    public function testTheEntryAndExitOfTheDayAreTheOnesInTheLedger(): void
    {
        $entrada = $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13'); // 09:00
        $this->marca('meal_start', '2026-12-13T20:00:00.000000Z', '2026-12-13'); // 14:00
        $this->marca('meal_end', '2026-12-13T21:00:00.000000Z', '2026-12-13'); // 15:00
        $this->marca('out', '2026-12-14T00:00:00.000000Z', '2026-12-13'); // 18:00

        $trabajador = $this->porCodigo($this->portal('2026-12-13'))['EMP-001'];

        self::assertSame('09:00', $trabajador['entrada']);
        self::assertSame('18:00', $trabajador['salida']);
        self::assertFalse($trabajador['enCurso'], 'con salida el turno está cerrado');
        self::assertSame('sin_turno', $trabajador['estado']);

        self::assertCount(4, $trabajador['marcas'], 'las cuatro marcas del día, en orden');
        self::assertSame(
            ['entrada', 'comida_inicio', 'comida_fin', 'salida'],
            array_column($trabajador['marcas'], 'tipo'),
        );
        self::assertSame($entrada, $trabajador['marcas'][0]['id']);
        self::assertSame('09:00', $trabajador['marcas'][0]['horaLocal']);
        self::assertSame('entrada', $trabajador['marcas'][0]['etiqueta']);
        self::assertSame('18:00', $trabajador['ultima']['horaLocal']);
        self::assertSame('2026-12-13', $trabajador['ultima']['dia']);

        // El portal no publica horas trabajadas: son del informe y se piden allí.
        self::assertArrayNotHasKey('segundos', $trabajador);
        self::assertArrayNotHasKey('hhmm', $trabajador);
    }

    /**
     * La invariante que el contrato promete: `enCurso` y la incidencia `jornada_incompleta` son
     * la misma pregunta. Se contrastan las dos contra el mismo libro, forma por forma, para que
     * no puedan volver a separarse sin que la suite lo diga.
     *
     * 15:00 UTC son las 09:00 en el centro (America/Monterrey, UTC−6 en diciembre).
     */
    public function testThePortalAndTheReportAgreeOnWhetherTheShiftIsOpen(): void
    {
        /** @var array<string, list<array{string, int}>> $formas hora UTC de cada marca */
        $formas = [
            'EMP-001' => [['in', 15], ['out', 18], ['in', 19]],              // volvió: abierto
            'EMP-002' => [['in', 15], ['out', 18]],                         // cerrado
            'EMP-003' => [['in', 15], ['meal_start', 18], ['meal_end', 19]], // comida sin salir: abierto
            'EMP-004' => [['in', 15], ['out', 18], ['in', 19], ['out', 23]], // dos tramos cerrados
            'EMP-005' => [['out', 18]],                                     // salida sin entrada
        ];

        foreach (array_keys($formas) as $codigo) {
            if ($codigo !== 'EMP-001') {
                $this->segundaPersona($codigo, 'Trabajador de Prueba');
            }
        }
        foreach ($formas as $codigo => $marcas) {
            foreach ($marcas as [$kind, $hora]) {
                $this->marca($kind, sprintf('2026-12-13T%02d:00:00.000000Z', $hora), '2026-12-13', $codigo);
            }
        }

        $portal = $this->porCodigo($this->portal('2026-12-13'));

        $informe = new Informe($this->database->pdo());
        $reporte = $informe->build(
            $this->actor(),
            $informe->periodo('', '2026-12-13', '2026-12-13', self::ZONA),
        );

        $jornadaAbierta = [];
        /** @var list<array<string, mixed>> $trabajadores */
        $trabajadores = $reporte['trabajadores'];
        foreach ($trabajadores as $trabajador) {
            $jornadaAbierta[(string) $trabajador['codigo']] = in_array(
                Informe::INCIDENCIA_JORNADA_INCOMPLETA,
                array_column($trabajador['dias'][0]['incidencias'], 'tipo'),
                true,
            );
        }

        self::assertCount(count($formas), $jornadaAbierta, 'el informe tiene que ver a las cinco personas');
        foreach (array_keys($formas) as $codigo) {
            self::assertSame(
                $jornadaAbierta[$codigo],
                $portal[$codigo]['enCurso'],
                sprintf('%s: el portal y el informe no dicen lo mismo sobre si el día quedó abierto', $codigo),
            );
        }

        // Quien salió al mediodía y volvió conserva su primera entrada y la última salida, pero
        // está en turno: era justo lo que se perdía con «hay entrada y no hay salida».
        self::assertFalse($jornadaAbierta['EMP-004'], 'dos tramos cerrados no dejan el día abierto');
        self::assertSame('09:00', $portal['EMP-001']['entrada']);
        self::assertSame('12:00', $portal['EMP-001']['salida']);
        self::assertSame('en_turno', $portal['EMP-001']['estado']);
        self::assertSame(2, $this->portal('2026-12-13')['totales']['enTurno'], 'EMP-001 y EMP-003');
    }

    public function testADayWithoutMarksShowsTheLastMarkOfAnotherDay(): void
    {
        $this->marca('in', '2026-12-12T15:00:00.000000Z', '2026-12-12');
        $this->marca('out', '2026-12-13T00:00:00.000000Z', '2026-12-12'); // 18:00 del 12

        $trabajador = $this->porCodigo($this->portal('2026-12-13'))['EMP-001'];

        self::assertSame([], $trabajador['marcas'], 'las marcas del 12 no son las del 13');
        self::assertNull($trabajador['entrada']);
        self::assertNull($trabajador['salida']);
        self::assertSame('sin_turno', $trabajador['estado']);
        self::assertSame('18:00', $trabajador['ultima']['horaLocal'], 'la última marca es del día anterior');
        self::assertSame('2026-12-12', $trabajador['ultima']['dia']);
    }

    public function testACorrectedMarkIsNotListedButTheOneThatReplacesItIs(): void
    {
        $original = $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13'); // 09:00
        $this->marca('out', '2026-12-14T00:00:00.000000Z', '2026-12-13'); // 18:00

        $nueva = $this->newUid();
        (new Ledger($this->database->pdo()))->correctPunch(
            new PunchRecord(
                $nueva,
                'EMP-001',
                self::ZONA,
                '2026-12-13',
                'in',
                $this->instant('2026-12-13T15:30:00.000000Z'),
                'web',
                $original,
            ),
            $this->newUid(),
            'supervisora@ixaya.test',
            'La persona llegó treinta minutos después de lo que marcó el terminal',
            $this->instant('2026-12-14T18:00:00.000000Z'),
        );

        $trabajador = $this->porCodigo($this->portal('2026-12-13'))['EMP-001'];

        self::assertCount(2, $trabajador['marcas'], 'la corregida y la salida: no se duplica la entrada');
        self::assertSame('09:30', $trabajador['entrada'], 'cuenta la marca vigente');
        self::assertSame($nueva, $trabajador['marcas'][0]['id']);
        self::assertSame($original, $trabajador['marcas'][0]['corrigeA']);
        self::assertSame('18:00', $trabajador['salida']);
    }

    public function testAMarkSaysWhetherItIsInTheQueueOrSealed(): void
    {
        $uid = $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13');

        $antes = $this->porCodigo($this->portal('2026-12-13'))['EMP-001']['marcas'][0];
        self::assertSame('en_cola', $antes['sello']['estado'], 'sin token no hay sello');
        self::assertSame(0, $antes['sello']['intentos']);
        self::assertNull($antes['sello']['folio']);

        // El PSC contesta y la cola guarda la constancia: la marca pasa a «sellada».
        $cola = new SealQueue($this->database->pdo());
        $trabajo = $cola->claim(1)[0];
        $cola->markSealed($trabajo['uid'], new SealRecord(
            punchUid: $uid,
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: $this->hashOf($uid),
            policyOid: '1.2.3.4.1',
            serialNumber: '7',
            genTime: $this->instant('2026-12-13T15:00:05.000000Z'),
        ));

        $despues = $this->porCodigo($this->portal('2026-12-13'))['EMP-001']['marcas'][0];
        self::assertSame('sellada', $despues['sello']['estado']);
        self::assertSame('7', $despues['sello']['folio']);
        self::assertSame('1.2.3.4.1', $despues['sello']['politica']);
        self::assertSame('2026-12-13T15:00:05.000000Z', $despues['sello']['selloUtc']);
    }

    public function testTheSealingStateIsNotClaimedWithoutAPsc(): void
    {
        $portal = $this->portal('2026-12-13');

        self::assertFalse($portal['sellado']['activo'], 'un transporte de pruebas no es un PSC');
    }

    public function testAWorkerMayNotReadThePortal(): void
    {
        $this->expectException(AccessDenied::class);

        (new Portal($this->database->pdo()))->build($this->actor(Role::Worker));
    }

    public function testAnImpossibleDayIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->portal('2026-02-30');
    }

    public function testAnUnknownSiteIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);

        (new Portal($this->database->pdo()))->build($this->actor(), '', 'NO-EXISTE');
    }

    public function testWithoutADayItUsesTheDayOfTheServer(): void
    {
        $portal = (new Portal($this->database->pdo()))->build($this->actor());

        // El día del portal es el del calendario del centro que da PostgreSQL, el mismo que
        // entraría en `shift_date`; el proceso web no lo decide.
        self::assertSame($portal['servidor']['dia'], $portal['dia']);
        self::assertSame('America/Monterrey', $portal['servidor']['zona']);
    }

    public function testAMarkOfADeactivatedPersonIsStillInTheList(): void
    {
        $this->segundaPersona('EMP-002', 'Trabajador de Prueba');
        $this->database->pdo()->exec("UPDATE worker SET active = false WHERE code = 'EMP-002'");
        $this->marca('in', '2026-12-13T15:00:00.000000Z', '2026-12-13', 'EMP-002');

        $porCodigo = $this->porCodigo($this->portal('2026-12-13'));

        self::assertFalse($porCodigo['EMP-002']['activo'], 'el portal dice que está dada de baja');
        self::assertCount(1, $porCodigo['EMP-002']['marcas'], 'y no esconde las marcas que existen');
        self::assertSame('en_turno', $porCodigo['EMP-002']['estado']);
    }

    /* ------------------------------------------------------------------ apoyo */

    /** @return array<string, mixed> */
    private function portal(string $dia): array
    {
        return (new Portal($this->database->pdo()))->build($this->actor(), $dia);
    }

    /**
     * @param array<string, mixed> $portal
     * @return array<string, array<string, mixed>>
     */
    private function porCodigo(array $portal): array
    {
        /** @var list<array<string, mixed>> $trabajadores */
        $trabajadores = $portal['trabajadores'];

        $porCodigo = [];
        foreach ($trabajadores as $trabajador) {
            $porCodigo[(string) $trabajador['codigo']] = $trabajador;
        }

        return $porCodigo;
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

    private function segundaPersona(string $code, string $name): void
    {
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => $code, ':name' => $name]);
    }

    /** La huella de una marca, tal como la guardó el libro: el sello se ata a ese hash. */
    private function hashOf(string $uid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT encode(record_hash, \'hex\') AS hash FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $uid]);

        return (string) $statement->fetchColumn();
    }

    private function actor(Role $role = Role::Supervisor): Actor
    {
        return new Actor('00000000-0000-4000-8000-000000000001', 'supervisora@ixaya.test', $role, 'EMP-001');
    }
}
