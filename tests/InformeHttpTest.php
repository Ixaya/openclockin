<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Ledger;
use OpenClockIn\PunchRecord;
use OpenClockIn\Session;

/**
 * El informe por HTTP: la pantalla y el CSV.
 *
 * Se pide con una sesión real (entrar por el formulario) porque lo que se prueba es lo que
 * ve quien administra, no una llamada al dominio: el alcance por rol, el 400 de un periodo
 * imposible, las cabeceras del fichero y el formato declarado del CSV.
 *
 * Los datos son sintéticos: EMP-001 «Trabajadora de Prueba» en MTY-01.
 */
final class InformeHttpTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';
    private const ZONA = 'MTY-01';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);

        // Una supervisora es otra persona: la base no permite dos cuentas para la misma.
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => 'EMP-002', ':name' => 'Supervisora de Prueba']);
        $this->database->seedAccount('EMP-002', self::PASSWORD, 'supervisor', 'supervisora@ixaya.test');
    }

    public function testTheReportPageShowsTheHoursComputedByHand(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        $response = $this->get('/informe?desde=2026-12-01&hasta=2026-12-01', $this->supervisor());

        self::assertSame(200, $response->status);
        self::assertStringContainsString('EMP-001', $response->body);
        self::assertStringContainsString('Trabajadora de Prueba', $response->body);
        self::assertStringContainsString('9:00', $response->body, '09:00 a 18:00 son nueve horas');
        self::assertStringContainsString('9,00', $response->body);
        self::assertStringContainsString('2026-12-01', $response->body);
        self::assertStringContainsString('Descargar el CSV del periodo', $response->body);
        self::assertStringContainsString('No clasifica horas extra', $response->body, 'el informe no etiqueta horas extra');
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? '');
    }

    public function testTheCsvIsADownloadWithTheDeclaredFormat(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('meal_start', '2026-12-01T20:00:00.000000Z', '2026-12-01');
        $this->marca('meal_end', '2026-12-01T21:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-02T00:00:00.000000Z', '2026-12-01');

        $response = $this->get('/informe.csv?desde=2026-12-01&hasta=2026-12-01', $this->supervisor());

        self::assertSame(200, $response->status);
        self::assertSame('text/csv; charset=UTF-8; header=present', $response->headers['Content-Type'] ?? '');
        self::assertSame(
            'attachment; filename="informe-2026-12-01_2026-12-01.csv"',
            $response->headers['Content-Disposition'] ?? '',
        );

        $lineas = explode("\r\n", $response->body);
        self::assertStringStartsWith("\xEF\xBB\xBF", $response->body, 'UTF-8 con BOM');
        self::assertSame(
            "\xEF\xBB\xBFtipo_fila;codigo_trabajador;nombre;centro;dia;entrada;salida;comida_minutos;pausa_minutos;trabajado_hhmm;horas;incidencias;marcas_alternativas;desfase_alternativo_minutos",
            $lineas[0],
        );
        self::assertSame(
            'dia;EMP-001;"Trabajadora de Prueba";MTY-01;2026-12-01;09:00;18:00;60;0;8:00;8,00;;0;',
            $lineas[1],
            'ocho horas con una de comida, con decimales de coma y horas locales del centro',
        );
        self::assertSame(
            'total;EMP-001;"Trabajadora de Prueba";MTY-01;;;;;;8:00;8,00;"0 incidencias";0;',
            $lineas[2],
        );
        self::assertStringNotContainsString('@', $response->body, 'el informe no lleva correos ni identificadores de acceso');
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? '');
    }

    public function testOneWorkerOneDayOneIssueReadsInSingular(): void
    {
        // G6: con una sola persona y un solo día, «1 trabajadores · 1 días» y «1 incidencias»
        // se leen mal en la primera pantalla que ve quien instala.
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');

        $pagina = $this->get('/informe?desde=2026-12-01&hasta=2026-12-01', $this->supervisor());

        self::assertSame(200, $pagina->status);
        self::assertStringContainsString('1 trabajador · 1 día de calendario', $pagina->body);
        self::assertStringNotContainsString('1 trabajadores', $pagina->body);
        self::assertStringNotContainsString('1 días', $pagina->body);

        $csv = $this->get('/informe.csv?desde=2026-12-01&hasta=2026-12-01', $this->supervisor());

        self::assertSame(200, $csv->status);
        self::assertStringContainsString('"1 incidencia"', $csv->body);
        self::assertStringNotContainsString('1 incidencias', $csv->body);
    }

    public function testTheReportAndTheCsvNeedASession(): void
    {
        foreach (['/informe', '/informe.csv'] as $ruta) {
            $response = $this->app()->handle(new Request('GET', $ruta));

            self::assertSame(303, $response->status, $ruta);
            self::assertSame('/entrar?motivo=sesion', $response->headers['Location'], $ruta);
        }
    }

    public function testAWorkerCannotSeeAnotherWorkersReport(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01', 'EMP-002');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01', 'EMP-002');

        $cookie = $this->worker();

        foreach (['/informe', '/informe.csv'] as $ruta) {
            $response = $this->get($ruta . '?desde=2026-12-01&hasta=2026-12-01&trabajador=EMP-002', $cookie);

            self::assertSame(403, $response->status, $ruta);
            self::assertStringContainsString('sólo puede ver sus propias horas', $response->body);
            self::assertStringNotContainsString('19:00', $response->body, 'ni una hora de la otra persona');
        }
    }

    public function testAWorkerAsksForTheirOwnReportAndGetsIt(): void
    {
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01');
        $this->marca('out', '2026-12-01T19:00:00.000000Z', '2026-12-01');
        $this->marca('in', '2026-12-01T15:00:00.000000Z', '2026-12-01', 'EMP-002');

        $response = $this->get('/informe?desde=2026-12-01&hasta=2026-12-01', $this->worker());

        self::assertSame(200, $response->status);
        self::assertStringContainsString('EMP-001', $response->body);
        self::assertStringContainsString('4:00', $response->body, '09:00 a 13:00 son cuatro horas');
        self::assertStringNotContainsString('EMP-002', $response->body, 'no ve a la otra persona');
    }

    public function testAPeriodThatIsNotAPeriodIsA400(): void
    {
        foreach ([
            '/informe?desde=2026-12-31&hasta=2026-12-01',
            '/informe?desde=2026-02-30&hasta=2026-03-01',
            '/informe?periodo=trimestre',
            '/informe.csv?desde=2026-12-01&hasta=2029-12-01',
            '/informe?centro=NO-EXISTE',
        ] as $ruta) {
            $response = $this->get($ruta, $this->supervisor());

            self::assertSame(400, $response->status, $ruta);
        }
    }

    public function testThePresetOfThePeriodIsResolvedByTheServer(): void
    {
        $response = $this->get('/informe?periodo=mes', $this->supervisor());

        self::assertSame(200, $response->status);
        self::assertStringContainsString('<strong>Mes</strong>', $response->body, 'el preset en curso se marca');
        self::assertMatchesRegularExpression(
            '/name="desde" type="date" value="\d{4}-\d{2}-01"/',
            $response->body,
            'un mes empieza el día 1 y las fechas resueltas se ven en el formulario',
        );
    }

    public function testPostingToTheReportIsRefused(): void
    {
        $response = $this->app()->handle(new Request('POST', '/informe'));

        self::assertSame(405, $response->status);
    }

    public function testTheReportIsLinkedFromTheNavigation(): void
    {
        $panel = $this->get('/panel', $this->worker());

        self::assertSame(200, $panel->status);
        self::assertStringContainsString('href="/informe"', $panel->body);
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    private function get(string $path, string $cookie): Response
    {
        $query = [];
        $target = $path;
        if (str_contains($path, '?')) {
            [$target, $raw] = explode('?', $path, 2);
            parse_str($raw, $query);
        }

        return $this->app()->handle(new Request('GET', $target, $query, [], ['oci_sesion' => $cookie]));
    }

    private function worker(): string
    {
        return $this->login('EMP-001');
    }

    private function supervisor(): string
    {
        return $this->login('supervisora@ixaya.test');
    }

    /** Entra por el formulario y devuelve la cookie de la sesión que nace en ese POST. */
    private function login(string $code): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $form->headers['Set-Cookie'] ?? '', $cookie);
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $form->body, $csrf);

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $csrf[1],
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie[1]]));

        self::assertSame(303, $response->status, 'la entrada de ' . $code . ' tenía que funcionar');
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $response->headers['Set-Cookie'] ?? '', $nueva);
        self::assertNotEmpty($nueva, 'al entrar se estrena la cookie');

        return $nueva[1];
    }

    /** Guarda una marca como la guardaría quien ficha: por el libro. */
    private function marca(
        string $kind,
        string $occurredAt,
        string $shiftDate,
        string $workerCode = 'EMP-001',
    ): void {
        (new Ledger($this->database->pdo()))->appendPunch(new PunchRecord(
            $this->newUid(),
            $workerCode,
            self::ZONA,
            $shiftDate,
            $kind,
            $this->instant($occurredAt),
            'web',
        ));
    }
}
