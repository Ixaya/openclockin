<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Ledger;
use OpenClockIn\SealRecord;
use OpenClockIn\Tests\Support\LocalTsa;
use OpenClockIn\Tests\Support\TimestampFixture;
use PDO;

/**
 * Criterio de aceptación de la cola, medido con el proceso de verdad (`bin/seal-worker`)
 * contra una TSA local: el PSC caído no pierde marcas, el PSC que vuelve sella sin tocar
 * la marca ni su hora, dos workers en paralelo no duplican constancias y el transporte de
 * pruebas se niega a funcionar en producción.
 */
final class SealWorkerTest extends LedgerTestCase
{
    public function testTwentyMarksSurviveAPscOutageAndAreSealedWhenItComesBack(): void
    {
        $pdo = $this->database->pdo();
        $hashes = $this->marks(20);
        $before = $this->marksAsStored();

        // 1. PSC caído: puerto donde no escucha nadie.
        $down = $this->runWorker([
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => 'http://127.0.0.1:' . $this->closedPort() . '/tst',
            'OPENCLOCKIN_PSC_TIMEOUT' => '2',
        ]);

        self::assertSame(0, $down['exit'], 'un PSC caído no es un error del proceso: ' . $down['output']);
        self::assertStringContainsString('intentos 20 · selladas 0 · en cola 20 · revisión 0', $down['output']);

        self::assertSame(20, $this->rows('punch'), 'las 20 marcas se guardaron igual');
        self::assertSame(0, $this->rows('seal'), 'y ninguna dice «sellada»: no hay constancia');
        self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM punch_status WHERE is_sealed")->fetchColumn());
        self::assertSame(20, (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state = 'failed' AND attempts = 1")->fetchColumn());
        self::assertSame($before, $this->marksAsStored(), 'la caída del PSC no cambia ninguna marca ni su hora');

        $status = $this->runWorker(['OPENCLOCKIN_PSC_TRANSPORT' => 'fixture'], ['--status']);
        self::assertSame(0, $status['exit']);
        self::assertMatchesRegularExpression('/por sellar\s+20 \(en vuelo ahora: 0\)/', $status['output']);
        self::assertMatchesRegularExpression('/fallidos\s+20/', $status['output']);
        self::assertStringContainsString('más antigua', $status['output']);
        self::assertStringContainsString('no se pudo hablar con el PSC', $status['output']);

        // 2. El PSC vuelve: el primer reintento espera un segundo (retroceso 1 s, 5 s, 30 s…).
        usleep(1_200_000);
        $up = $this->runWorker($this->tsaEnvironment());

        self::assertSame(0, $up['exit'], 'salida: ' . $up['output']);
        self::assertStringContainsString('selladas 20', $up['output']);

        self::assertSame(20, $this->rows('seal'), 'las 20 quedaron selladas');
        self::assertSame(0, (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state <> 'sealed'")->fetchColumn());
        self::assertSame($before, $this->marksAsStored(), 'se selló sin cambiar la marca ni su hora');

        // La huella que se selló es la de cada marca, y la firma la acepta openssl.
        $seals = $pdo->query(
            'SELECT encode(s.message_imprint, \'hex\') AS imprint, encode(p.record_hash, \'hex\') AS hash,
                    encode(s.token, \'hex\') AS token
               FROM seal s JOIN punch p ON p.uid = s.punch_uid'
        )->fetchAll();
        self::assertCount(20, $seals);
        foreach ($seals as $seal) {
            self::assertSame($seal['hash'], $seal['imprint'], 'el sello compromete el hash de la marca');
            self::assertContains($seal['hash'], $hashes);
        }

        // G9: la columna tsa_subject se llena desde el `tsa [0] GeneralName` del TSTInfo, no se
        // queda NULL aunque el token diga quién firmó.
        $sujetos = $pdo->query('SELECT DISTINCT tsa_subject FROM seal')->fetchAll(\PDO::FETCH_COLUMN);
        self::assertCount(1, $sujetos, 'las 20 constancias son de la misma TSA');
        self::assertSame(
            'DirName:/C=MX/O=Ixaya Local Test TSA/CN=OpenClockIn Local Test TSA',
            $sujetos[0],
            'la etiqueta del firmante sale del token, con el mismo texto que imprime openssl',
        );

        // Y viaja en el recibo: la columna no se queda dentro de la base.
        $uidSellado = (string) $pdo->query('SELECT punch_uid FROM seal ORDER BY gen_time LIMIT 1')->fetchColumn();
        $bundle = (new Ledger($pdo))->issueEvidenceBundle($uidSellado);
        /** @var array{seal: array{tsa_subject: string|null}} $documento */
        $documento = json_decode($bundle['canonical'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($sujetos[0], $documento['seal']['tsa_subject'], 'el recibo publica la etiqueta del firmante');

        $verify = $this->runCommand(
            ['bin/verify-chain'],
            ['OPENCLOCKIN_TSA_CAFILE' => LocalTsa::caFile()],
        );
        self::assertSame(0, $verify['exit'], 'la cadena completa verifica: ' . $verify['output']);

        $status = $this->runWorker(['OPENCLOCKIN_PSC_TRANSPORT' => 'fixture'], ['--status']);
        self::assertMatchesRegularExpression('/selladas\s+20/', $status['output']);
        self::assertMatchesRegularExpression('/por sellar\s+0/', $status['output']);
    }

    public function testTwoWorkersInParallelSealFiftyMarksWithoutDuplicates(): void
    {
        $pdo = $this->database->pdo();
        $this->marks(50);

        [$first, $second] = $this->runTwoWorkersInParallel();

        self::assertSame(0, $first['exit'], 'salida del primero: ' . $first['output']);
        self::assertSame(0, $second['exit'], 'salida del segundo: ' . $second['output']);

        self::assertSame(50, $this->rows('seal'), 'una constancia por marca, ni una más');
        self::assertSame(50, $this->rows('punch'), 'la cola no crea marcas');
        self::assertSame(
            50,
            (int) $pdo->query('SELECT count(DISTINCT serial_number) FROM seal')->fetchColumn(),
            'cada constancia tiene su propio serialNumber: nadie selló la misma marca dos veces',
        );
        self::assertSame(
            0,
            (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state <> 'sealed'")->fetchColumn(),
        );

        // Entre los dos procesos se hicieron exactamente 50 intentos: ni trabajo repetido ni
        // trabajos que se quedaron sin dueño.
        $attempts = $this->sumAttempts($first['output']) + $this->sumAttempts($second['output']);
        self::assertSame(50, $attempts, 'intentos repartidos entre los dos: ' . $first['output'] . ' | ' . $second['output']);
    }

    /**
     * Idempotencia: si el proceso murió después de recibir el token y antes de guardarlo, el
     * reintento pide otro y se encuentra la `UNIQUE` puesta. Se cierra el trabajo sin duplicar
     * ni fallar.
     */
    public function testARetryOverAnAlreadySealedMarkDoesNotDuplicateTheSeal(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        $hash = (new Ledger($pdo))->appendPunch($this->punch($uid));

        (new Ledger($pdo))->recordSeal(new SealRecord(
            punchUid: $uid,
            tokenDer: TimestampFixture::punchToken(),
            messageImprintHex: $hash,
            policyOid: '1.2.3.4.1',
            serialNumber: '77',
            genTime: $this->instant('2026-12-13T14:03:08.000000Z'),
        ));

        $result = $this->runWorker($this->tsaEnvironment());

        self::assertSame(0, $result['exit'], 'salida: ' . $result['output']);
        self::assertStringContainsString('selladas 1', $result['output']);
        self::assertSame(1, $this->rows('seal'), 'la constancia que existía es la que queda');
        self::assertSame(
            '77',
            (string) $pdo->query('SELECT serial_number FROM seal')->fetchColumn(),
            'la primera constancia no se reescribe',
        );
        self::assertSame(
            0,
            (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state <> 'sealed'")->fetchColumn(),
            'y el trabajo se cierra, que es lo que evita reintentarlo para siempre',
        );
    }

    public function testTheFixtureTransportRefusesToRunInProduction(): void
    {
        $this->marks(1);

        $result = $this->runWorker($this->tsaEnvironment() + ['APP_ENV' => 'production']);

        self::assertNotSame(0, $result['exit'], 'el proceso tiene que negarse a arrancar');
        self::assertStringContainsString('no se puede usar con APP_ENV=production', $result['output']);
        self::assertStringContainsString('certificado autofirmado', $result['output']);
        self::assertSame(0, $this->rows('seal'), 'y no puede dejar constancias de mentira');
    }

    public function testTheStatusCommandSaysWhatIsMissing(): void
    {
        $pdo = $this->database->pdo();
        $this->marks(3);

        $first = $this->runWorker([
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => 'http://127.0.0.1:' . $this->closedPort() . '/tst',
            'OPENCLOCKIN_PSC_TIMEOUT' => '2',
        ]);
        self::assertSame(0, $first['exit']);

        $status = $this->runWorker([], ['--status']);

        self::assertSame(0, $status['exit'], 'salida: ' . $status['output']);
        self::assertStringContainsString('cola de sellado', $status['output']);
        self::assertMatchesRegularExpression('/por sellar\s+3 \(en vuelo ahora: 0\)/', $status['output']);
        self::assertMatchesRegularExpression('/fallidos\s+3/', $status['output']);
        self::assertMatchesRegularExpression('/revisión humana\s+0/', $status['output']);
        self::assertMatchesRegularExpression('/selladas\s+0/', $status['output']);
        self::assertMatchesRegularExpression('/tope alcanzado\s+0 \(de 5 intentos\)/', $status['output']);
        self::assertMatchesRegularExpression('/sin trabajo\s+0 marcas sin constancia y sin cola/', $status['output']);
        self::assertStringContainsString('últimos errores:', $status['output']);
        self::assertMatchesRegularExpression('/vuelve \d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z/', $status['output']);

        // La consulta de estado no habla con el PSC: no toca la cola.
        self::assertSame(
            3,
            (int) $pdo->query("SELECT count(*) FROM seal_job WHERE state = 'failed'")->fetchColumn(),
        );
    }

    /** @return list<string> hashes de las marcas creadas */
    private function marks(int $howMany): array
    {
        $ledger = new Ledger($this->database->pdo());
        $hashes = [];

        for ($index = 0; $index < $howMany; $index++) {
            $record = $this->punch(
                $this->newUid(),
                sprintf('2026-12-13T14:%02d:%02d.000000Z', $index % 60, $index % 60),
                $index % 2 === 0 ? 'in' : 'out',
            );
            $hashes[] = $ledger->appendPunch($record);
        }

        return $hashes;
    }

    /** @return list<string> lo que hay en `punch`, para comparar antes y después de sellar */
    private function marksAsStored(): array
    {
        return $this->database->pdo()->query(
            'SELECT uid::text || \'|\' || canonical || \'|\'
                    || to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') || \'|\'
                    || encode(record_hash, \'hex\') AS mark
               FROM punch ORDER BY uid'
        )->fetchAll(PDO::FETCH_COLUMN);
    }

    /** @return array<string, string> */
    private function tsaEnvironment(): array
    {
        return [
            'OPENCLOCKIN_PSC_TRANSPORT' => 'fixture',
            'OPENCLOCKIN_PSC_FIXTURE_DIR' => LocalTsa::directory(),
            'OPENCLOCKIN_PSC_POLICY_OID' => '1.2.3.4.1',
            'OPENCLOCKIN_TSA_CAFILE' => LocalTsa::caFile(),
        ];
    }

    /**
     * @param array<string, string> $environment
     * @param list<string> $arguments
     *
     * @return array{exit: int, output: string}
     */
    private function runWorker(array $environment, array $arguments = []): array
    {
        return $this->runCommand(array_merge(['bin/seal-worker'], $arguments), $environment);
    }

    /**
     * @param list<string> $command
     * @param array<string, string> $environment
     *
     * @return array{exit: int, output: string}
     */
    private function runCommand(array $command, array $environment): array
    {
        $values = array_filter(array_merge([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
            'OPENCLOCKIN_OPENSSL' => getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl',
        ], $environment), static fn (string $value): bool => $value !== '');

        $process = proc_open(
            array_merge([PHP_BINARY], [dirname(__DIR__) . '/' . $command[0]], array_slice($command, 1)),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            dirname(__DIR__),
            $values,
        );
        self::assertIsResource($process, 'no se pudo lanzar ' . $command[0]);

        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'output' => (string) $output];
    }

    /** @return array{0: array{exit: int, output: string}, 1: array{exit: int, output: string}} */
    private function runTwoWorkersInParallel(): array
    {
        $environment = array_filter(array_merge([
            'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
            'PGHOST' => getenv('PGHOST') ?: '127.0.0.1',
            'PGPORT' => getenv('PGPORT') ?: '5432',
            'PGUSER' => getenv('PGUSER') ?: '',
            'PGPASSWORD' => getenv('PGPASSWORD') ?: '',
            'PGDATABASE' => $this->database->name,
        ], $this->tsaEnvironment()), static fn (string $value): bool => $value !== '');

        $processes = [];
        $pipes = [];
        for ($worker = 0; $worker < 2; $worker++) {
            $processes[$worker] = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/bin/seal-worker', '--once'],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes[$worker],
                dirname(__DIR__),
                $environment,
            );
            self::assertIsResource($processes[$worker], 'no se pudo lanzar el worker ' . $worker);
        }

        $results = [];
        foreach ($processes as $worker => $process) {
            $output = stream_get_contents($pipes[$worker][1]) . stream_get_contents($pipes[$worker][2]);
            fclose($pipes[$worker][1]);
            fclose($pipes[$worker][2]);
            $results[$worker] = ['exit' => proc_close($process), 'output' => (string) $output];
        }

        return [$results[0], $results[1]];
    }

    private function sumAttempts(string $output): int
    {
        return preg_match('/intentos (\d+)/', $output, $matches) === 1 ? (int) $matches[1] : -1000;
    }

    private function closedPort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, 'no se pudo reservar un puerto: ' . $error);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    private function rows(string $table): int
    {
        return (int) $this->database->pdo()->query('SELECT count(*) FROM ' . $table)->fetchColumn();
    }
}
