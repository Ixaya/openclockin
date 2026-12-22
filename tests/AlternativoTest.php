<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use DateTimeImmutable;
use DateTimeZone;
use OpenClockIn\Actor;
use OpenClockIn\Alternativo\AlternativaRechazada;
use OpenClockIn\Alternativo\EventoAlternativo;
use OpenClockIn\Alternativo\FicheroContingencia;
use OpenClockIn\Alternativo\ImportadorContingencia;
use OpenClockIn\Alternativo\IngestaAlternativa;
use OpenClockIn\ChainVerifier;
use OpenClockIn\Informe;
use OpenClockIn\Instant;
use OpenClockIn\PunchCanonicalizer;
use OpenClockIn\PunchReader;
use OpenClockIn\Role;
use OpenClockIn\Terminal\ColaAlternativa;
use OpenClockIn\Terminal\Kiosko;
use OpenClockIn\Terminal\RedCaida;
use OpenClockIn\Terminal\RelojTerminal;
use OpenClockIn\Terminal\SistemaDesfasado;
use OpenClockIn\Terminal\TransporteTerminal;
use OpenClockIn\Tests\Support\TransporteDePrueba;

/**
 * El registro alternativo de la Disposición Séptima fracción VI.
 *
 * Las pruebas están escritas como lo que la norma exige, no como lo que el código hace:
 * la hora original se conserva, el evento entra una sola vez, la cadena sigue verificando,
 * el desvío se declara y el fichero importado dos veces no duplica.
 */
final class AlternativoTest extends LedgerTestCase
{
    private const ZONA = 'MTY-01';

    // ---------------------------------------------------------------- incorporación

    public function testTheAlternativeMarkEntersTheBookWithItsOriginalHourAndItsOwnOrigin(): void
    {
        // 09:00 en Monterrey (UTC-6 en diciembre) = 15:00 UTC.
        $capturada = '2026-12-14T15:00:00.000000Z';

        $resultado = $this->ingesta()->incorporar($this->evento('ev-1', $capturada));

        // La hora que declaró el terminal es la que entró al libro. Ni se recalcula ni se toca.
        self::assertSame($capturada, $resultado['occurred_at']);
        self::assertSame($capturada, $this->occurredAtDe($resultado['uid']), 'occurred_at guardado = hora capturada');
        self::assertSame($capturada, $resultado['captured_at']);
        self::assertFalse($resultado['duplicado']);

        $fila = $this->database->pdo()
            ->query("SELECT origin, to_char(shift_date, 'YYYY-MM-DD') AS dia FROM punch WHERE uid = '{$resultado['uid']}'")
            ->fetch();
        self::assertSame('alternativo', $fila['origin'], 'la marca declara que fue alternativa');
        self::assertSame('2026-12-14', $fila['dia'], 'el día de trabajo sale del calendario del centro');

        // Y la anotación que hace visible el desfase.
        $anotacion = $this->database->pdo()
            ->query("SELECT event_id, canal, device_code, offset_seconds FROM punch_alternativo")
            ->fetch();
        self::assertSame('ev-1', $anotacion['event_id']);
        self::assertSame('kiosco', $anotacion['canal']);
        self::assertSame('KIOSKO-1', $anotacion['device_code']);
        self::assertSame(600, (int) $anotacion['offset_seconds'], 'el desvío conocido se guarda con la marca');
    }

    public function testTheSameEventTwiceEntersOnceAndTheDuplicateIsDiscarded(): void
    {
        $primera = $this->ingesta()->incorporar($this->evento('ev-2', '2026-12-14T15:00:00.000000Z'));
        $segunda = $this->ingesta()->incorporar($this->evento('ev-2', '2026-12-14T15:00:00.000000Z'));

        self::assertFalse($primera['duplicado']);
        self::assertTrue($segunda['duplicado'], 'el segundo envío del mismo evento es un duplicado');
        self::assertSame($primera['uid'], $segunda['uid'], 'el duplicado no crea otra marca: devuelve la que había');
        self::assertSame(1, $this->contar('SELECT count(*) FROM punch'));
        self::assertSame(1, $this->contar('SELECT count(*) FROM punch_alternativo'));
    }

    public function testAShiftDateAt2330BelongsToThatDayEvenIfItIsIncorporatedLater(): void
    {
        // 23:30 del 14 en Monterrey = 05:30 UTC del 15.
        $resultado = $this->ingesta()->incorporar($this->evento('ev-3', '2026-12-15T05:30:00.000000Z'));

        self::assertSame(
            '2026-12-14',
            (string) $this->database->pdo()
                ->query("SELECT to_char(shift_date, 'YYYY-MM-DD') FROM punch WHERE uid = '{$resultado['uid']}'")
                ->fetchColumn(),
            'la marca pertenece al día del calendario del centro, no al día UTC',
        );
    }

    public function testTheBookDoesNotAcceptAnAlternativeMarkThatLiesAboutItsHour(): void
    {
        // La anotación no puede separarse de la marca: si `captured_at` no es `occurred_at`, la
        // base rechaza la fila. Se prueba por la puerta del dueño de la tabla, que es la única
        // que puede intentarlo.
        $resultado = $this->ingesta()->incorporar($this->evento('ev-4', '2026-12-14T15:00:00.000000Z'));

        $this->expectException(\PDOException::class);
        $this->database->pdo()->exec(sprintf(
            "INSERT INTO punch_alternativo (event_id, punch_uid, canal, captured_at, offset_seconds, clock_reference_at)
             VALUES ('ev-otro', '%s', 'kiosco', '2026-12-14 19:00:00+00', 600, '2026-12-14 14:00:00+00')",
            $resultado['uid'],
        ));
    }

    public function testTheChainStillVerifiesWithAlternativeMarksInTheBook(): void
    {
        for ($i = 1; $i <= 5; $i++) {
            $this->ingesta()->incorporar($this->evento(
                'ev-cadena-' . $i,
                sprintf('2026-12-14T1%d:00:00.000000Z', $i),
            ));
        }

        $report = (new ChainVerifier($this->database->pdo()))->verifyAll();

        self::assertSame([], $report['failures'], 'la marca alternativa entra por el camino normal y la cadena cierra');
        self::assertCount(5, $report['punches']);
    }

    public function testAnActiveWorkerAndAnUnknownCentreAreNotInvented(): void
    {
        $this->database->pdo()->exec("UPDATE worker SET active = false WHERE code = 'EMP-001'");

        try {
            $this->ingesta()->incorporar($this->evento('ev-5', '2026-12-14T15:00:00.000000Z'));
            self::fail('una persona de baja no puede fichar');
        } catch (AlternativaRechazada $e) {
            self::assertSame(AlternativaRechazada::PERSONA_INACTIVA, $e->motivo);
        }

        $this->database->pdo()->exec("UPDATE worker SET active = true WHERE code = 'EMP-001'");

        try {
            $this->ingesta()->incorporar(new EventoAlternativo(
                'ev-6',
                'EMP-001',
                'NO-EXISTE',
                'in',
                $this->instant('2026-12-14T15:00:00.000000Z'),
                'kiosco',
            ));
            self::fail('un centro inexistente no puede recibir una marca');
        } catch (AlternativaRechazada $e) {
            self::assertSame(AlternativaRechazada::CENTRO_DESCONOCIDO, $e->motivo);
        }

        self::assertSame(0, $this->contar('SELECT count(*) FROM punch'));
    }

    // ---------------------------------------------------------------- fichero de contingencia

    public function testImportingTheSameContingencyFileTwiceCreatesNoDuplicates(): void
    {
        $fichero = $this->ficheroCsvDeCincoMarcas();
        $importador = ImportadorContingencia::withPdo($this->database->pdo());

        $primera = $importador->importar($fichero, self::SECRETO);
        $segunda = $importador->importar($fichero, self::SECRETO);

        self::assertSame(5, $primera['incorporadas']);
        self::assertSame(0, $primera['duplicadas']);
        self::assertTrue($primera['firmado']);

        self::assertSame(0, $segunda['incorporadas'], 'la segunda importación no crea ni una marca');
        self::assertSame(5, $segunda['duplicadas'], 'las cinco se reconocen como duplicadas y se descartan');

        self::assertSame(5, $this->contar('SELECT count(*) FROM punch'));
        self::assertSame(5, $this->contar('SELECT count(*) FROM punch_alternativo'));
    }

    public function testTheHoursOfTheContingencyFileAreTheOnesInTheFile(): void
    {
        $importador = ImportadorContingencia::withPdo($this->database->pdo());
        $acta = $importador->importar($this->ficheroCsvDeCincoMarcas(), self::SECRETO);

        $horas = array_column($acta['marcas'], 'occurred_at');
        self::assertSame([
            '2026-12-14T15:00:00.000000Z',
            '2026-12-14T18:00:00.000000Z',
            '2026-12-14T19:00:00.000000Z',
            '2026-12-14T23:00:00.000000Z',
            '2026-12-14T23:30:00.000000Z',
        ], $horas, 'la hora original de cada renglón entra tal cual');

        // Y lo guardado es exactamente lo declarado, marca por marca.
        foreach ($acta['marcas'] as $marca) {
            self::assertSame($marca['captured_at'], $this->occurredAtDe($marca['uid']));
        }
    }

    public function testAFileWithABadSignatureIsRejectedBeforeTouchingTheBook(): void
    {
        $fichero = str_replace('firma: hmac-sha256=', 'firma: hmac-sha256=00', $this->ficheroCsvDeCincoMarcas());

        try {
            ImportadorContingencia::withPdo($this->database->pdo())->importar($fichero, self::SECRETO);
            self::fail('una firma que no cuadra no puede entrar');
        } catch (AlternativaRechazada $e) {
            self::assertSame(AlternativaRechazada::FIRMA_INVALIDA, $e->motivo);
        }

        self::assertSame(0, $this->contar('SELECT count(*) FROM punch'), 'no se tocó el libro');
    }

    public function testAFileWithoutSignatureIsRejectedWhenTheInstanceHasASecret(): void
    {
        $sinFirma = preg_replace('/^# firma:.*$/m', '', $this->ficheroCsvDeCincoMarcas());

        try {
            ImportadorContingencia::withPdo($this->database->pdo())->importar((string) $sinFirma, self::SECRETO);
            self::fail('si la instancia tiene secreto, un fichero sin firma no puede entrar');
        } catch (AlternativaRechazada $e) {
            self::assertSame(AlternativaRechazada::SIN_FIRMA, $e->motivo);
        }

        self::assertSame(0, $this->contar('SELECT count(*) FROM punch'));
    }

    public function testTheJsonFormatSignsAndVerifiesTheSameWay(): void
    {
        $documento = [
            'motor' => 'STPS',
            'marcas' => [[
                'evento' => 'json-1',
                'persona' => 'EMP-001',
                'centro' => self::ZONA,
                'tipo' => 'in',
                'hora' => '2026-12-14T15:00:00.000000Z',
                'desfase_segundos' => 0,
                'reloj_referencia' => '2026-12-14T14:00:00.000000Z',
            ]],
        ];
        $fichero = FicheroContingencia::firmarJson($documento, self::SECRETO);

        $acta = ImportadorContingencia::withPdo($this->database->pdo())->importar($fichero, self::SECRETO);

        self::assertSame(1, $acta['incorporadas']);
        self::assertTrue($acta['firmado']);
        self::assertSame('2026-12-14T15:00:00.000000Z', $acta['marcas'][0]['occurred_at']);
    }

    public function testAnImpossibleHourIsNotIncorporated(): void
    {
        $futuro = Instant::now()->modify('+3 days');

        $this->expectException(AlternativaRechazada::class);
        $this->ingesta()->incorporar(new EventoAlternativo(
            'ev-futuro',
            'EMP-001',
            self::ZONA,
            'in',
            $futuro,
            'kiosco',
            'KIOSKO-1',
            Instant::now(),
            0,
        ));
    }

    // ---------------------------------------------------------------- kiosko sin red

    public function testWithoutNetworkFiveMarksStayOnTheTerminalAndEnterWhenTheNetworkIsBack(): void
    {
        $dir = $this->directorioTerminal();
        $sistema = new SistemaDesfasado(0);
        $reloj = new RelojTerminal($dir . '/' . RelojTerminal::FILE, $sistema);
        $reloj->sincronizar(Instant::now());

        $transporte = new TransporteDePrueba($this->database->pdo());
        $kiosko = new Kiosko(
            $reloj,
            new ColaAlternativa($dir . '/' . ColaAlternativa::FILE),
            $transporte,
            $sistema,
            self::ZONA,
            'KIOSKO-1',
        );

        // Red caída a propósito: el transporte no entrega nada.
        $transporte->caida = true;

        $capturadas = [];
        for ($i = 0; $i < 5; $i++) {
            $marca = $kiosko->capturar('EMP-001', $i % 2 === 0 ? 'in' : 'out');
            $capturadas[] = $marca;
            self::assertSame('alternativo', $marca['estado'], 'sin red la marca queda como alternativa');
            self::assertSame($i + 1, $marca['pendientes'], 'cada marca se apunta en el terminal');
        }

        self::assertCount(5, $kiosko->pendientes(), 'las cinco están apuntadas en el terminal');
        self::assertSame(0, $this->contar('SELECT count(*) FROM punch'), 'y el libro todavía no sabe nada');

        // Vuelve la red.
        $transporte->caida = false;
        $acta = $kiosko->sincronizar();

        self::assertSame('entregada', $acta['estado']);
        self::assertSame(5, $acta['incorporadas']);
        self::assertSame(0, $acta['pendientes'], 'la cola del terminal queda vacía');
        self::assertSame(5, $this->contar('SELECT count(*) FROM punch'), 'una fila por marca, ni una más');

        // Y la hora que se capturó es exactamente la que se guardó.
        foreach ($capturadas as $i => $marca) {
            $uid = (string) $this->database->pdo()
                ->query(sprintf(
                    "SELECT p.uid FROM punch p JOIN punch_alternativo a ON a.punch_uid = p.uid WHERE a.event_id = '%s'",
                    $marca['evento']['evento'],
                ))
                ->fetchColumn();
            self::assertNotSame('', $uid, 'la marca ' . $i . ' está en el libro');
            self::assertSame($marca['evento']['hora'], $this->occurredAtDe($uid));
        }

        $report = (new ChainVerifier($this->database->pdo()))->verifyAll();
        self::assertSame([], $report['failures'], 'verify-chain sigue en cero fallos');
    }

    public function testSyncingTwiceDoesNotDuplicateTheMarks(): void
    {
        $dir = $this->directorioTerminal();
        $sistema = new SistemaDesfasado(0);
        $reloj = new RelojTerminal($dir . '/' . RelojTerminal::FILE, $sistema);
        $reloj->sincronizar(Instant::now());

        $transporte = new TransporteDePrueba($this->database->pdo());
        $transporte->caida = true;
        $kiosko = new Kiosko(
            $reloj,
            new ColaAlternativa($dir . '/' . ColaAlternativa::FILE),
            $transporte,
            $sistema,
            self::ZONA,
            'KIOSKO-1',
        );

        $kiosko->capturar('EMP-001', 'in');
        $kiosko->capturar('EMP-001', 'out');

        $transporte->caida = false;
        $primera = $kiosko->sincronizar();
        $segunda = $kiosko->sincronizar();

        self::assertSame(2, $primera['incorporadas']);
        self::assertSame(0, $segunda['presentadas'], 'la segunda sincronización no tiene nada que entregar');
        self::assertSame(2, $this->contar('SELECT count(*) FROM punch'));
    }

    public function testADeviatedTerminalClockIsMeasuredAndItsMarkKeepsTheReferenceHour(): void
    {
        $dir = $this->directorioTerminal();
        // El reloj del aparato va 10 minutos adelantado: el caso de la tarjeta.
        $sistema = new SistemaDesfasado(600);
        $reloj = new RelojTerminal($dir . '/' . RelojTerminal::FILE, $sistema);

        $referencia = Instant::now();
        $sincronizacion = $reloj->sincronizar($referencia);

        self::assertSame(600, $sincronizacion['desfase_segundos'], 'el desvío medido es de 10 minutos');

        $ahora = $reloj->ahora();
        self::assertLessThanOrEqual(2, abs($ahora->getTimestamp() - $referencia->getTimestamp()), 'la hora corregida es la de referencia');
        self::assertSame(600, $reloj->desfaseSegundos());

        $transporte = new TransporteDePrueba($this->database->pdo());
        $transporte->caida = true;
        $kiosko = new Kiosko(
            $reloj,
            new ColaAlternativa($dir . '/' . ColaAlternativa::FILE),
            $transporte,
            $sistema,
            self::ZONA,
            'KIOSKO-1',
        );

        $marca = $kiosko->capturar('EMP-001', 'in');
        self::assertSame(600, $marca['desfase_segundos']);
        self::assertFalse($marca['sin_referencia']);

        $transporte->caida = false;
        $kiosko->sincronizar();

        // El desvío queda registrado en la anotación…
        self::assertSame(
            600,
            (int) $this->database->pdo()->query('SELECT offset_seconds FROM punch_alternativo')->fetchColumn(),
        );
        // …y se dice en el registro exportado.
        $informe = $this->informe($marca['evento']['hora']);
        self::assertSame(1, $informe['totales']['marcas_alternativas']);
        self::assertSame(10, $informe['trabajadores'][0]['dias'][0]['desfase_alternativo_minutos']);
    }

    public function testWithoutAnyReferenceTheTerminalSaysSoInsteadOfInventingTheOffset(): void
    {
        $dir = $this->directorioTerminal();
        $sistema = new SistemaDesfasado(0);
        $reloj = new RelojTerminal($dir . '/' . RelojTerminal::FILE, $sistema);

        $transporte = new TransporteDePrueba($this->database->pdo());
        $kiosko = new Kiosko(
            $reloj,
            new ColaAlternativa($dir . '/' . ColaAlternativa::FILE),
            $transporte,
            $sistema,
            self::ZONA,
            'KIOSKO-1',
        );

        $marca = $kiosko->capturar('EMP-001', 'in');

        self::assertTrue($marca['sin_referencia'], 'sin referencia de reloj se declara');
        self::assertNull($marca['desfase_segundos'], 'no se finge un desvío de cero');
        self::assertNull($marca['evento']['desfase_segundos']);
    }

    // ---------------------------------------------------------------- lectura: panel e informe

    public function testThePanelShowsAnAlternativeMarkAsAlternative(): void
    {
        $resultado = $this->ingesta()->incorporar($this->evento('ev-panel', '2026-12-14T15:00:00.000000Z'));
        self::assertNotEmpty($resultado['uid']);

        $marcas = (new PunchReader($this->database->pdo()))->recent($this->actor());

        self::assertTrue($marcas[0]['alternativa']);
        self::assertSame(600, $marcas[0]['desfase_segundos']);
        self::assertSame('kiosco', $marcas[0]['alt_canal']);
    }

    public function testTheExportedReportDeclaresTheAlternativeMarksAndTheOffset(): void
    {
        $resultado = $this->ingesta()->incorporar($this->evento('ev-informe', '2026-12-14T15:00:00.000000Z'));
        self::assertNotEmpty($resultado['uid']);

        $informe = $this->informe('2026-12-14T15:00:00.000000Z');
        $dia = $informe['trabajadores'][0]['dias'][0];

        self::assertSame(1, $dia['marcas_alternativas']);
        self::assertSame(10, $dia['desfase_alternativo_minutos']);
        self::assertNotEmpty($dia['alternativas_detalle']);
        self::assertStringContainsString('alternativa', $dia['alternativas_detalle'][0]);

        $csv = Informe::csv($informe);
        $lineas = explode("\r\n", $csv);
        self::assertStringContainsString('marcas_alternativas;desfase_alternativo_minutos', $lineas[0]);
        self::assertStringContainsString(';1;10', $lineas[1], 'el CSV del periodo declara la marca alternativa y el desfase');
    }

    // ---------------------------------------------------------------- utilidades

    private const SECRETO = 'secreto-de-contingencia-de-prueba';

    private function ingesta(): IngestaAlternativa
    {
        return new IngestaAlternativa($this->database->pdo());
    }

    private function evento(string $evento, string $capturada): EventoAlternativo
    {
        return new EventoAlternativo(
            $evento,
            'EMP-001',
            self::ZONA,
            'in',
            $this->instant($capturada),
            'kiosco',
            'KIOSKO-1',
            $this->instant($capturada)->modify('-10 minutes'),
            600,
        );
    }

    private function occurredAtDe(string $uid): string
    {
        return (string) $this->database->pdo()
            ->query(sprintf(
                "SELECT to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM punch WHERE uid = '%s'",
                $uid,
            ))
            ->fetchColumn();
    }

    private function contar(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }

    private function directorioTerminal(): string
    {
        $dir = sys_get_temp_dir() . '/oc-terminal-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o770, true);

        return $dir;
    }

    /** Cinco marcas de una hoja llenada a mano, firmadas como las firmaría el centro. */
    private function ficheroCsvDeCincoMarcas(): string
    {
        $filas = [
            ['cont-1', 'EMP-001', self::ZONA, 'in', '2026-12-14T15:00:00.000000Z', '0', '2026-12-14T14:00:00.000000Z'],
            ['cont-2', 'EMP-001', self::ZONA, 'meal_start', '2026-12-14T18:00:00.000000Z', '0', '2026-12-14T14:00:00.000000Z'],
            ['cont-3', 'EMP-001', self::ZONA, 'meal_end', '2026-12-14T19:00:00.000000Z', '600', '2026-12-14T14:00:00.000000Z'],
            ['cont-4', 'EMP-001', self::ZONA, 'out', '2026-12-14T23:00:00.000000Z', '600', '2026-12-14T14:00:00.000000Z'],
            ['cont-5', 'EMP-001', self::ZONA, 'in', '2026-12-14T23:30:00.000000Z', '600', '2026-12-14T14:00:00.000000Z'],
        ];

        $datos = implode(';', FicheroContingencia::COLUMNAS) . "\n";
        foreach ($filas as $fila) {
            $datos .= implode(';', $fila) . "\n";
        }

        $firma = hash_hmac('sha256', $datos, self::SECRETO);

        return '# ' . FicheroContingencia::CANON . "\n"
            . '# firma: hmac-sha256=' . $firma . "\n"
            . $datos;
    }

    /** @return array<string, mixed> */
    private function informe(string $horaCapturada): array
    {
        $informe = new Informe($this->database->pdo());
        $dia = substr($horaCapturada, 0, 10);
        $periodo = $informe->periodo('', $dia, $dia, self::ZONA, $dia);

        return $informe->build($this->actor(), $periodo, self::ZONA);
    }

    private function actor(Role $role = Role::Supervisor): Actor
    {
        return new Actor(
            '00000000-0000-4000-8000-000000000001',
            'supervisora@ixaya.test',
            $role,
            'EMP-001',
        );
    }
}
