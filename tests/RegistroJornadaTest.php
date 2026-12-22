<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\Alternativa;
use OpenClockIn\Instant;
use OpenClockIn\Ledger;
use OpenClockIn\PunchRecord;
use OpenClockIn\RegistroJornada;
use OpenClockIn\Role;
use OpenClockIn\Uuid;
use InvalidArgumentException;

/**
 * El documento de la Disposición Cuarta tiene que decir qué registros fueron alternativos.
 *
 * No basta con que la marca esté en el libro: si el documento que se entrega no lo declara,
 * la autoridad ve una marca en línea donde hubo una captura sin red. Aquí se comprueba la
 * fila marcada, el desvío de reloj y el CSV exportado.
 */
final class RegistroJornadaTest extends LedgerTestCase
{
    private const CLAVE = 'clave-de-prueba-de-alternativos';
    private string|false $claveAnterior;

    protected function setUp(): void
    {
        parent::setUp();
        $this->claveAnterior = getenv('OPENCLOCKIN_ALTERNATIVE_KEY');
        putenv('OPENCLOCKIN_ALTERNATIVE_KEY=' . self::CLAVE);
    }

    protected function tearDown(): void
    {
        putenv($this->claveAnterior === false
            ? 'OPENCLOCKIN_ALTERNATIVE_KEY'
            : 'OPENCLOCKIN_ALTERNATIVE_KEY=' . $this->claveAnterior);
        parent::tearDown();
    }

    public function testTheDocumentDeclaresTheAlternativeRecordAndItsClockSkew(): void
    {
        $evento = $this->evento([
            'occurred_at' => '2026-12-13T14:03:07.123456Z',
            'captured_at' => '2026-12-13T14:13:07.123456Z',
        ]);
        (new Alternativa($this->database->pdo()))->incorporar([$evento], Alternativa::SOURCE_KIOSK);

        // Una marca en línea, para que el documento tenga las dos clases y no se confunda.
        (new Ledger($this->database->pdo()))->appendPunch(new PunchRecord(
            Uuid::v4(),
            'EMP-001',
            'MTY-01',
            '2026-12-13',
            'out',
            $this->instant('2026-12-13T23:00:00.000000Z'),
            'web',
        ));

        $documento = (new RegistroJornada($this->database->pdo()))->documento(
            $this->admin(),
            ['desde' => '2026-12-13', 'hasta' => '2026-12-13', 'preset' => 'personalizado', 'zona' => 'America/Monterrey'],
        );

        self::assertSame(2, $documento['resumen']['registros']);
        self::assertSame(1, $documento['resumen']['alternativos']);
        self::assertSame(600, $documento['resumen']['desvio_maximo_segundos']);

        $alternativos = array_values(array_filter(
            $documento['registros'],
            static fn (array $registro): bool => $registro['origen_registro'] === 'alternativo',
        ));
        self::assertCount(1, $alternativos);
        $fila = $alternativos[0];

        self::assertSame($evento['occurred_at'], $fila['hora_utc'], 'la hora original viaja intacta al documento');
        self::assertSame('terminal', $fila['origen']);
        self::assertSame('kiosk', $fila['fuente_alternativa']);
        self::assertSame('KIOSCO-1', $fila['terminal']);
        self::assertSame(600, $fila['desvio_reloj_segundos']);
        self::assertSame($evento['captured_at'], $fila['capturado_en']);
        self::assertNotSame('', $fila['incorporado_en']);

        $enLinea = array_values(array_filter(
            $documento['registros'],
            static fn (array $registro): bool => $registro['origen_registro'] === 'en_linea',
        ));
        self::assertCount(1, $enLinea);
        self::assertNull($enLinea[0]['desvio_reloj_segundos'], 'una marca en línea no declara desvío');

        $csv = RegistroJornada::csv($documento);
        self::assertStringContainsString("origen_registro;desvio_reloj_segundos", $csv);
        self::assertStringContainsString(";terminal;alternativo;600;", $csv);
        self::assertStringContainsString(";web;en_linea;;", $csv);
    }

    public function testAWorkerOnlyExportsTheirOwnRecord(): void
    {
        $this->database->pdo()->exec("INSERT INTO worker (code, full_name) VALUES ('EMP-002', 'Otra Persona')");
        $periodo = ['desde' => '2026-12-13', 'hasta' => '2026-12-13', 'preset' => 'personalizado', 'zona' => 'America/Monterrey'];

        $this->expectException(AccessDenied::class);
        (new RegistroJornada($this->database->pdo()))->documento($this->worker(), $periodo, '', 'EMP-002');
    }

    public function testAnInvalidCalendarDayIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new RegistroJornada($this->database->pdo()))->documento(
            $this->admin(),
            ['desde' => '2026-02-30', 'hasta' => '2026-12-13', 'preset' => 'personalizado', 'zona' => 'UTC'],
        );
    }

    private function admin(): Actor
    {
        return new Actor('cuenta-admin', 'admin', Role::Admin, null);
    }

    private function worker(): Actor
    {
        return new Actor('cuenta-emp-001', 'EMP-001', Role::Worker, 'EMP-001');
    }

    /**
     * @param array<string, mixed> $cambios
     * @return array<string, mixed>
     */
    private function evento(array $cambios = []): array
    {
        $evento = array_merge([
            'event_uid' => $this->newUid(),
            'terminal_code' => 'KIOSCO-1',
            'worker_code' => 'EMP-001',
            'site_code' => 'MTY-01',
            'tipo' => 'entrada',
            'occurred_at' => '2026-12-13T14:03:07.123456Z',
            'captured_at' => '2026-12-13T14:13:07.123456Z',
            'clock_reference_at' => '2026-12-13T13:50:00.000000Z',
            'clock_offset_seconds' => 600,
            'source' => Alternativa::SOURCE_KIOSK,
        ], $cambios);
        $evento['signature'] = Alternativa::firmar($evento, self::CLAVE);

        return $evento;
    }
}
