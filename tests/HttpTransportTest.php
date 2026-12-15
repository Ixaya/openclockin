<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\OpensslTimestamp;
use OpenClockIn\Seal\HttpTransport;
use OpenClockIn\Seal\PscConfig;
use OpenClockIn\Seal\TransportException;
use OpenClockIn\Seal\TransportRefused;
use OpenClockIn\Tests\Support\LocalTsa;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimeStampRequest;
use OpenClockIn\Timestamp\TimeStampResponse;
use PHPUnit\Framework\TestCase;

/**
 * El camino real de red: POST al PSC con `application/timestamp-query` y la respuesta en
 * `application/timestamp-reply`, contra un PSC falso que habla RFC 3161 de verdad.
 *
 * Lo que fija: que un `granted` llega y se entiende; que lo que no es un TimeStampResp no
 * se confunde con uno; y qué se reintenta y qué no (un 400 no se arregla reintentando, un
 * 500 sí).
 */
final class HttpTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static int $port = 0;

    private static string $modeFile = '';

    private static string $tsaDirectory = '';

    public static function setUpBeforeClass(): void
    {
        self::$tsaDirectory = LocalTsa::directory();
        self::$port = self::freePort();
        self::$modeFile = tempnam(sys_get_temp_dir(), 'oc-mode-') ?: sys_get_temp_dir() . '/oc-mode';
        self::mode('ok');

        $descriptors = [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']];
        self::$server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, dirname(__DIR__) . '/tests/Support/fake-psc.php'],
            $descriptors,
            $pipes,
            dirname(__DIR__),
            [
                'PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin',
                'FAKE_PSC_TSA_DIR' => self::$tsaDirectory,
                'FAKE_PSC_MODE_FILE' => self::$modeFile,
            ],
        );

        self::waitForServer();
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
        }
        @unlink(self::$modeFile);
    }

    protected function setUp(): void
    {
        parent::setUp();
        self::mode('ok');
    }

    public function testAGrantedReplyComesBackOverHttpAndTheTokenVerifies(): void
    {
        $transport = new HttpTransport('http://127.0.0.1:' . self::$port, 10);
        $hash = hash('sha256', 'marca sellada por HTTP');

        $response = TimeStampResponse::fromDer($transport->query(self::request($hash)->toDer()));

        self::assertTrue($response->isGranted(), 'el PSC falso firma lo que se le manda');
        $token = $response->tokenDer();
        self::assertNotNull($token);

        $verification = (new OpensslTimestamp(caFile: LocalTsa::caFile()))->verify($token, $hash);
        self::assertSame('ok', $verification['status'], 'openssl acepta el token: ' . $verification['detail']);
    }

    public function testAProxyServingHtmlIsNotAReplyAndIsWorthRetrying(): void
    {
        self::mode('wrong-type');

        $exception = $this->expectTransportFailure(permanent: false);

        self::assertStringContainsString('text/html', $exception->getMessage());
    }

    public function testA500IsTransientBecauseThePscMayComeBack(): void
    {
        self::mode('http-500');

        $exception = $this->expectTransportFailure(permanent: false);

        self::assertStringContainsString('500', $exception->getMessage());
    }

    public function testA400IsPermanentBecauseRepeatingTheSameRequestChangesNothing(): void
    {
        self::mode('http-400');

        $exception = $this->expectTransportFailure(permanent: true);

        self::assertStringContainsString('400', $exception->getMessage());
    }

    public function testAPortWhereNobodyListensIsTransient(): void
    {
        $closed = self::freePort();
        $transport = new HttpTransport('http://127.0.0.1:' . $closed, 2);

        try {
            $transport->query(self::request(hash('sha256', 'sin PSC'))->toDer());
            self::fail('hablar con un puerto cerrado no puede devolver una respuesta');
        } catch (TransportException $e) {
            self::assertFalse($e->permanent, 'una caída se reintenta');
        }
    }

    public function testTheFixtureTransportCannotBeUsedInProduction(): void
    {
        $this->withEnvironment(['APP_ENV' => 'production', 'OPENCLOCKIN_PSC_TRANSPORT' => 'fixture'], function (): void {
            $config = PscConfig::fromEnvironment();
            self::assertTrue($config->isProduction());

            $this->expectException(TransportRefused::class);
            $this->expectExceptionMessage('no se puede usar con APP_ENV=production');
            $config->assertUsable();
        });
    }

    public function testInProductionThePscHasToBeReachedOverHttps(): void
    {
        $this->withEnvironment(
            ['APP_ENV' => 'production', 'OPENCLOCKIN_PSC_TRANSPORT' => 'http', 'OPENCLOCKIN_PSC_URL' => 'http://psc.example/tst'],
            function (): void {
                $this->expectException(TransportRefused::class);
                $this->expectExceptionMessage('tiene que ir por HTTPS');
                PscConfig::fromEnvironment()->assertUsable();
            },
        );
    }

    public function testAnEmptyUrlIsRefusedInsteadOfTryingSomethingClever(): void
    {
        $this->withEnvironment(['APP_ENV' => 'development', 'OPENCLOCKIN_PSC_TRANSPORT' => 'http'], function (): void {
            $this->expectException(TransportRefused::class);
            $this->expectExceptionMessage('OPENCLOCKIN_PSC_URL está vacío');
            PscConfig::fromEnvironment()->transport();
        });
    }

    public function testAPolicyThatIsNotAnOidStopsTheProcessInsteadOfTheQueue(): void
    {
        $this->withEnvironment(
            [
                'APP_ENV' => 'development',
                'OPENCLOCKIN_PSC_TRANSPORT' => 'fixture',
                'OPENCLOCKIN_PSC_POLICY_OID' => '9.9.9',
            ],
            function (): void {
                $this->expectException(TransportRefused::class);
                $this->expectExceptionMessage('OPENCLOCKIN_PSC_POLICY_OID no es un OID válido');
                PscConfig::fromEnvironment()->transport();
            },
        );
    }

    public function testTheConfiguredTransportTellsWhetherItIsATestDouble(): void
    {
        $this->withEnvironment(
            [
                'APP_ENV' => 'development',
                'OPENCLOCKIN_PSC_TRANSPORT' => 'fixture',
                'OPENCLOCKIN_PSC_FIXTURE_DIR' => LocalTsa::directory(),
            ],
            function (): void {
                $transport = PscConfig::fromEnvironment()->transport();
                self::assertTrue($transport->isTestDouble(), 'la TSA local no es un PSC');
                self::assertStringContainsString('no es un PSC', $transport->describe());
            },
        );

        $http = new HttpTransport('https://psc.example/tst');
        self::assertFalse($http->isTestDouble());
        self::assertSame('https://psc.example/tst', $http->describe());
    }

    private function expectTransportFailure(bool $permanent): TransportException
    {
        $transport = new HttpTransport('http://127.0.0.1:' . self::$port, 10);

        try {
            $transport->query(self::request(hash('sha256', 'lo que sea'))->toDer());
        } catch (TransportException $e) {
            self::assertSame($permanent, $e->permanent, 'clasificación del fallo: ' . $e->getMessage());

            return $e;
        }

        self::fail('el transporte aceptó una respuesta que no es un TimeStampResp');
    }

    private static function request(string $hashHex): TimeStampRequest
    {
        return new TimeStampRequest((string) hex2bin($hashHex), null, DigestAlgorithm::Sha256, '424242', true);
    }

    private static function mode(string $mode): void
    {
        file_put_contents(self::$modeFile, $mode);
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertIsResource($socket, 'no se pudo reservar un puerto: ' . $error);
        $name = stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
    }

    private static function waitForServer(): void
    {
        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            $connection = @fsockopen('127.0.0.1', self::$port, $errno, $error, 0.2);
            if (is_resource($connection)) {
                fclose($connection);

                return;
            }
            usleep(50_000);
        }

        self::fail('el PSC falso no arrancó en 127.0.0.1:' . self::$port);
    }

    /** @param array<string, string> $values */
    private function withEnvironment(array $values, callable $body): void
    {
        $previous = [];
        foreach ($values as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            $body();
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }
}
