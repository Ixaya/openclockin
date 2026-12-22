<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Alternativa;
use OpenClockIn\Instant;
use OpenClockIn\Tests\Support\TimestampFixture;
use PDOException;
use RuntimeException;

/**
 * Aceptación del registro alternativo, medida contra PostgreSQL real:
 *
 *  · 5 eventos capturados sin red entran al libro con **su** hora original, una sola fila
 *    por evento, y `bin/verify-chain` sigue en 0;
 *  · reenviar el mismo lote no crea una segunda marca (idempotencia por `event_uid`);
 *  · un reloj desviado 10 minutos queda declarado y se lee en la anotación;
 *  · la bandeja es append-only: ni se edita la captura ni se borra;
 *  · una firma manipulado no entra.
 */
final class AlternativaTest extends LedgerTestCase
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

    public function testFiveOfflineMarksKeepTheirOriginalHourAndTheChainVerifiesThem(): void
    {
        $eventos = [];
        foreach (['entrada', 'comida_inicio', 'comida_fin', 'pausa_inicio', 'salida'] as $indice => $tipo) {
            $eventos[] = $this->evento([
                'tipo' => $tipo,
                'occurred_at' => sprintf('2026-12-13T14:%02d:07.123456Z', $indice),
                'captured_at' => sprintf('2026-12-13T14:%02d:07.123456Z', $indice + 10),
            ]);
        }

        $resultado = (new Alternativa($this->database->pdo()))->incorporar($eventos, Alternativa::SOURCE_KIOSK);

        self::assertCount(5, $resultado['incorporadas'], 'las 5 tienen que incorporarse');
        self::assertSame([], $resultado['duplicadas']);
        self::assertSame([], $resultado['rechazadas']);
        self::assertSame(5, $this->countRows('SELECT count(*) FROM punch'), 'una fila por marca, ni una más');
        self::assertSame(5, $this->countRows('SELECT count(*) FROM alternative_event WHERE punch_uid IS NOT NULL'));

        // La hora que se guardó es exactamente la que capturó el terminal, no la de llegada.
        foreach ($eventos as $evento) {
            $guardada = $this->database->pdo()->prepare(
                'SELECT to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS ocurrida,
                        to_char(created_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS recibida,
                        origin
                   FROM punch WHERE uid = :uid'
            );
            $guardada->execute([':uid' => $evento['event_uid']]);
            $fila = $guardada->fetch();
            self::assertIsArray($fila);
            self::assertSame($evento['occurred_at'], $fila['ocurrida'], 'la hora original se conserva intacta');
            self::assertNotSame($fila['recibida'], $fila['ocurrida'], 'la incorporación es posterior a la captura');
            self::assertSame('terminal', $fila['origin'], 'el canal es el del kiosko; lo alternativo va en la anotación');
        }

        // El desvío declarado está en la anotación, no escondido en una diferencia de horas.
        $anotacion = (new Alternativa($this->database->pdo()))->deMarca($eventos[0]['event_uid']);
        self::assertIsArray($anotacion);
        self::assertSame(600, $anotacion['clock_offset_seconds'], 'el reloj del terminal iba 10 min adelantado');
        self::assertSame('kiosk', $anotacion['source']);
        self::assertSame($eventos[0]['occurred_at'], $anotacion['occurred_at']);
        self::assertNotSame('', $anotacion['incorporated_at']);

        // El recibo descargable también lo declara: no se presenta como una marca en línea.
        $recibo = (new \OpenClockIn\Ledger($this->database->pdo()))
            ->issueEvidenceBundle($eventos[0]['event_uid'])['canonical'];
        $documento = json_decode($recibo, true, 64, JSON_THROW_ON_ERROR);
        self::assertSame(600, $documento['record']['alternative']['clock_offset_seconds']);
        self::assertSame('KIOSCO-1', $documento['record']['alternative']['terminal_code']);
        self::assertNotSame('', $documento['record']['alternative']['incorporated_at']);

        $verificado = $this->runVerifyChain();
        self::assertSame(0, $verificado['exit'], 'bin/verify-chain tenía que salir 0: ' . $verificado['output']);
        self::assertStringContainsString('0 fallos', $verificado['output']);
    }

    public function testASecondDeliveryOfTheSameBatchCreatesNoSecondRow(): void
    {
        $eventos = [$this->evento(), $this->evento(['tipo' => 'salida'])];
        $alternativa = new Alternativa($this->database->pdo());

        $primera = $alternativa->incorporar($eventos, Alternativa::SOURCE_KIOSK);
        $segunda = $alternativa->incorporar($eventos, Alternativa::SOURCE_KIOSK);

        self::assertCount(2, $primera['incorporadas']);
        self::assertCount(2, $segunda['duplicadas'], 'el segundo envío se descarta entero');
        self::assertSame([], $segunda['incorporadas']);
        self::assertSame(2, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(2, $this->countRows('SELECT count(*) FROM alternative_event'));
    }

    public function testTheSameEventUidWithDifferentContentIsStillADuplicate(): void
    {
        $primero = $this->evento();
        $segundo = $this->evento([
            'event_uid' => $primero['event_uid'],
            'occurred_at' => '2026-12-13T15:00:00.000000Z',
            'captured_at' => '2026-12-13T15:10:00.000000Z',
        ]);

        $alternativa = new Alternativa($this->database->pdo());
        $alternativa->incorporar([$primero], Alternativa::SOURCE_KIOSK);
        $resultado = $alternativa->incorporar([$segundo], Alternativa::SOURCE_KIOSK);

        self::assertSame([$primero['event_uid']], $resultado['duplicadas']);
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'));
        $guardada = $this->database->pdo()->query(
            'SELECT to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') FROM punch'
        )->fetchColumn();
        self::assertSame($primero['occurred_at'], $guardada, 'el duplicado no reescribe la hora original');
    }

    public function testATamperedEventIsRejectedBeforeTouchingTheLedger(): void
    {
        $evento = $this->evento(['occurred_at' => '2026-12-13T14:03:07.123456Z']);
        $evento['occurred_at'] = '2026-12-13T09:00:00.000000Z'; // se cambia después de firmar

        $resultado = (new Alternativa($this->database->pdo()))->incorporar([$evento], Alternativa::SOURCE_KIOSK);

        self::assertSame([], $resultado['incorporadas']);
        self::assertCount(1, $resultado['rechazadas']);
        self::assertStringContainsString('firma', $resultado['rechazadas'][0]['motivo']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(0, $this->countRows('SELECT count(*) FROM alternative_event'));
    }

    public function testAnInactivePersonIsRejectedAndTheReasonIsReturned(): void
    {
        $this->database->pdo()->exec("UPDATE worker SET active = false WHERE code = 'EMP-001'");

        $resultado = (new Alternativa($this->database->pdo()))->incorporar(
            [$this->evento()],
            Alternativa::SOURCE_KIOSK,
        );

        self::assertCount(1, $resultado['rechazadas']);
        self::assertStringContainsString('inactiva', $resultado['rechazadas'][0]['motivo']);
        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'));
    }

    public function testAFileEventEntersAsApiOrigin(): void
    {
        $evento = $this->evento(['source' => Alternativa::SOURCE_FILE]);
        $resultado = (new Alternativa($this->database->pdo()))->incorporar([$evento], Alternativa::SOURCE_FILE);

        self::assertCount(1, $resultado['incorporadas']);
        $origin = $this->database->pdo()->query('SELECT origin FROM punch')->fetchColumn();
        self::assertSame('api', $origin, 'un fichero de contingencia es un canal de integración, no un terminal');
    }

    public function testTheInboxIsAppendOnly(): void
    {
        $evento = $this->evento();
        (new Alternativa($this->database->pdo()))->incorporar([$evento], Alternativa::SOURCE_KIOSK);
        $pdo = $this->database->pdo();

        foreach ([
            'UPDATE alternative_event SET captured_at = now()',
            'UPDATE alternative_event SET clock_offset_seconds = 0',
            'DELETE FROM alternative_event',
            'UPDATE alternative_event SET incorporated_at = now()',
        ] as $sql) {
            $rechazado = false;
            try {
                $pdo->exec($sql);
            } catch (PDOException) {
                $rechazado = true;
            }
            self::assertTrue($rechazado, 'la bandeja tenía que rechazar: ' . $sql);
        }

        self::assertSame(1, $this->countRows('SELECT count(*) FROM alternative_event'), 'nada se borró');
    }

    public function testWithoutAKeyNothingIsIncorporated(): void
    {
        putenv('OPENCLOCKIN_ALTERNATIVE_KEY=');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OPENCLOCKIN_ALTERNATIVE_KEY');
        (new Alternativa($this->database->pdo()))->incorporar([$this->evento()], Alternativa::SOURCE_KIOSK);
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

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }

    /** @return array{exit: int, output: string} */
    private function runVerifyChain(): array
    {
        $command = [PHP_BINARY, dirname(__DIR__) . '/bin/verify-chain'];

        $environment = array_filter([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_TSA_CAFILE' => TimestampFixture::caFile(),
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], static fn (string $value): bool => $value !== '');

        $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__), $environment);
        self::assertIsResource($process, 'no se pudo lanzar bin/verify-chain');

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }
}
