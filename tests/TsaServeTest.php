<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Seal\HttpTransport;
use OpenClockIn\Seal\SealClient;
use OpenClockIn\Tests\Support\FakeNtp;
use OpenClockIn\Tests\Support\InstanceTsa;
use OpenClockIn\Tests\Support\TsaServer;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimeStampRequest;
use OpenClockIn\Timestamp\TimeStampResponse;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * La TSA propia de la instancia, medida por HTTP de verdad.
 *
 * Lo que se comprueba aquí no es «que el servicio arranca»: es que un token emitido por
 * `bin/tsa-serve` lo **acepta** `openssl ts -verify` con la CA de la instancia, que el nonce
 * vuelve, que la serie crece y no se repite tras reiniciar, que el certificado viaja cuando
 * se pide, y que el producto sella contra ella declarando `self_signed` —es decir, un sello
 * propio, no una constancia de un PSC acreditado—.
 *
 * La clave y la CA se generan al vuelo con `scripts/make-instance-tsa.sh`; el reloj es un
 * servidor SNTP falso, para que la compuerta mida algo real sin depender de internet.
 */
final class TsaServeTest extends TestCase
{
    private InstanceTsa $tsa;

    private FakeNtp $ntp;

    private TsaServer $server;

    protected function setUp(): void
    {
        $this->tsa = InstanceTsa::create();
        $this->ntp = FakeNtp::start(0.0);
        $this->server = TsaServer::start($this->tsa, $this->ntp->server);
    }

    protected function tearDown(): void
    {
        $this->server->stop();
        $this->ntp->stop();
    }

    public function testATimestampReplyOfTheInstanceTsaVerifiesAgainstItsOwnCa(): void
    {
        $hashHex = hash('sha256', 'una marca de prueba');

        $response = $this->stamp($hashHex);

        self::assertTrue($response->isGranted(), 'la TSA de la instancia tiene que conceder el sello');
        self::assertSame($this->tsa->policy, $response->token()?->policy());

        $token = $response->tokenDer();
        self::assertIsString($token);

        [$exit, $output] = $this->opensslVerify($token, $hashHex);
        self::assertSame(0, $exit, 'openssl no aceptó el token: ' . $output);
        self::assertStringContainsString('Verification: OK', $output);
    }

    public function testTheNonceOfTheAnswerIsTheOneThatWentOut(): void
    {
        $nonce = '987654321012345';
        $request = new TimeStampRequest(
            (string) hex2bin(hash('sha256', 'marca con nonce')),
            $this->tsa->policy,
            DigestAlgorithm::Sha256,
            $nonce,
            true,
        );

        $reply = (new HttpTransport($this->server->url()))->query($request->toDer());
        $response = TimeStampResponse::fromDer($reply);

        self::assertTrue($response->isGranted());
        self::assertSame($nonce, $response->token()?->nonce(), 'la respuesta tiene que contestar a esta petición, no a otra');
    }

    public function testTheCertificateTravelsInsideTheTokenWhenTheRequestAsksForIt(): void
    {
        $response = $this->stamp(hash('sha256', 'marca con certReq'));
        $token = $response->tokenDer();
        self::assertIsString($token);

        [$exit, $output] = $this->runTool(['openssl', 'pkcs7', '-inform', 'DER', '-in', '%FILE%', '-print_certs', '-noout'], $token);

        self::assertSame(0, $exit, $output);
        self::assertStringContainsString('CN=OpenClockIn instance TSA', $output);
        self::assertStringContainsString('CN=OpenClockIn instance CA', $output, 'el token tiene que llevar la cadena, no sólo el firmante');
    }

    public function testTheSerialNumberIsDifferentEachTimeAndKeepsGrowingAfterARestart(): void
    {
        $first = $this->serialOf($this->stamp(hash('sha256', 'primera')));
        $second = $this->serialOf($this->stamp(hash('sha256', 'segunda')));

        self::assertNotSame($first, $second, 'dos sellos no pueden compartir serialNumber');
        self::assertGreaterThan($first, $second, 'la serie tiene que crecer');

        $this->server->restart();

        $third = $this->serialOf($this->stamp(hash('sha256', 'tercera')));
        self::assertGreaterThan($second, $third, 'tras reiniciar, la serie tiene que seguir donde estaba');
        self::assertSame($third, (int) hexdec($this->tsa->serial()), 'la serie del fichero es la que se publica en /salud');
    }

    public function testTheProductSealsAgainstTheInstanceTsaAndDeclaresASelfSignedLevel(): void
    {
        $hashHex = hash('sha256', 'marca sellada contra la TSA propia');

        $this->withEnvironment([
            'APP_ENV' => 'development',
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => $this->server->url(),
            'OPENCLOCKIN_PSC_POLICY_OID' => $this->tsa->policy,
            'OPENCLOCKIN_TSA_CAFILE' => $this->tsa->caFile,
            'OPENCLOCKIN_TSA_INSTANCE' => '1',
        ], function () use ($hashHex): void {
            $outcome = SealClient::fromEnvironment()->seal('00000000-0000-4000-8000-000000000000', $hashHex);

            self::assertSame('sealed', $outcome->kind, 'el sello propio tiene que concederse: ' . $outcome->detail);
            self::assertNotNull($outcome->seal);
            self::assertSame('self_signed', $outcome->seal->level, 'un sello de nuestra clave nunca es psc_nom151');
            self::assertSame($this->tsa->policy, $outcome->seal->policyOid);
            self::assertNotNull($outcome->seal->caChainPem, 'la cadena con la que se verifica viaja con el sello');
        });
    }

    public function testAnEndpointThatIsNotDeclaredAsTheInstanceTsaStaysAsPsc(): void
    {
        $this->withEnvironment([
            'APP_ENV' => 'development',
            'OPENCLOCKIN_PSC_TRANSPORT' => 'http',
            'OPENCLOCKIN_PSC_URL' => $this->server->url(),
            'OPENCLOCKIN_PSC_POLICY_OID' => $this->tsa->policy,
            'OPENCLOCKIN_TSA_CAFILE' => $this->tsa->caFile,
        ], function (): void {
            $outcome = SealClient::fromEnvironment()->seal('00000000-0000-4000-8000-000000000000', hash('sha256', 'x'));

            self::assertSame('sealed', $outcome->kind, $outcome->detail);
            self::assertSame('psc_nom151', $outcome->seal?->level, 'sin declararlo, el nivel por omisión es el de un PSC');
        });
    }

    public function testARequestWithoutTheTimestampContentTypeIsRefused(): void
    {
        $response = $this->server->request('POST', '/', 'no es una petición de sello', [
            'Content-Type' => 'application/octet-stream',
        ]);

        self::assertSame(415, $response['status']);
    }

    public function testTheRootOnlyAnswersPost(): void
    {
        self::assertSame(405, $this->server->request('GET', '/')['status']);
        self::assertSame(404, $this->server->request('POST', '/otra-cosa')['status']);
    }

    public function testARequestThatAsksForContinueGetsItBeforeTheBody(): void
    {
        $request = new TimeStampRequest(
            (string) hex2bin(hash('sha256', 'marca con expect-continue')),
            $this->tsa->policy,
            DigestAlgorithm::Sha256,
            '77',
            true,
        );
        $body = $request->toDer();

        $socket = @stream_socket_client('tcp://127.0.0.1:' . $this->server->port(), $errorCode, $errorMessage, 5.0);
        self::assertIsResource($socket, 'no se pudo conectar: ' . $errorMessage);
        stream_set_timeout($socket, 10);

        fwrite($socket, sprintf(
            "POST / HTTP/1.1\r\nHost: 127.0.0.1\r\nContent-Type: application/timestamp-query\r\n"
            . "Expect: 100-continue\r\nContent-Length: %d\r\n\r\n",
            strlen($body),
        ));

        $interim = (string) fread($socket, 64);
        self::assertStringContainsString('100 Continue', $interim, 'el cliente que espera permiso tiene que recibirlo');

        fwrite($socket, $body);
        $raw = '';
        while (! feof($socket)) {
            $chunk = fread($socket, 8192);
            if ($chunk === false) {
                break;
            }
            $raw .= $chunk;
        }
        fclose($socket);

        self::assertStringContainsString('HTTP/1.1 200 OK', $raw);
        self::assertStringContainsString('application/timestamp-reply', $raw);
    }

    public function testHealthIsPublicAndDeclaresWhatTheSealIsAndWhatItIsNot(): void
    {
        $health = $this->server->health();

        self::assertTrue($health['ok']);
        self::assertSame('tsa-propia', $health['servicio']);
        self::assertSame('self_signed', $health['nivel']);
        self::assertSame($this->tsa->policy, $health['politica']);
        self::assertSame('sello propio de la instancia: no es una constancia NOM-151', $health['nota']);
        self::assertFalse($health['autenticacion'], 'en loopback no hace falta credencial');
    }

    public function testExposedOutsideLoopbackItRequiresTheInstanceSecret(): void
    {
        $secret = str_repeat('k', 40);
        $exposed = TsaServer::start($this->tsa, $this->ntp->server, [
            'bind' => '0.0.0.0',
            'secret' => $secret,
        ]);

        try {
            $request = new TimeStampRequest(
                (string) hex2bin(hash('sha256', 'sin credencial')),
                $this->tsa->policy,
                DigestAlgorithm::Sha256,
                '42',
                true,
            );

            $without = $exposed->request('POST', '/', $request->toDer(), [
                'Content-Type' => 'application/timestamp-query',
            ]);
            self::assertSame(401, $without['status'], 'expuesta fuera de loopback, sin credencial no se sella');
            self::assertArrayHasKey('www-authenticate', $without['headers']);

            $wrong = $exposed->request('POST', '/', $request->toDer(), [
                'Content-Type' => 'application/timestamp-query',
                'Authorization' => 'Bearer ' . str_repeat('z', 40),
            ]);
            self::assertSame(401, $wrong['status']);

            $accepted = $exposed->request('POST', '/', $request->toDer(), [
                'Content-Type' => 'application/timestamp-query',
                'Authorization' => 'Bearer ' . $secret,
            ]);
            self::assertSame(200, $accepted['status']);
            self::assertSame('application/timestamp-reply', $accepted['headers']['content-type']);
            self::assertTrue(TimeStampResponse::fromDer($accepted['body'])->isGranted());
        } finally {
            $exposed->stop();
        }
    }

    private function stamp(string $hashHex): TimeStampResponse
    {
        $request = new TimeStampRequest(
            (string) hex2bin($hashHex),
            $this->tsa->policy,
            DigestAlgorithm::Sha256,
            (string) random_int(1, PHP_INT_MAX),
            true,
        );

        $reply = (new HttpTransport($this->server->url()))->query($request->toDer());

        return TimeStampResponse::fromDer($reply);
    }

    private function serialOf(TimeStampResponse $response): int
    {
        $serial = $response->token()?->serialNumber();
        self::assertIsString($serial, 'el token tiene que traer serialNumber');

        return (int) $serial;
    }

    /** @return array{0: int, 1: string} */
    private function opensslVerify(string $tokenDer, string $imprintHex): array
    {
        return $this->runTool(
            [getenv('OPENCLOCKIN_OPENSSL') ?: 'openssl', 'ts', '-verify', '-token_in', '-in', '%FILE%', '-digest', $imprintHex, '-CAfile', $this->tsa->caFile],
            $tokenDer,
        );
    }

    /**
     * @param list<string> $command `%FILE%` se sustituye por un fichero temporal con $stdin
     *
     * @return array{0: int, 1: string}
     */
    private function runTool(array $command, string $stdin): array
    {
        $path = tempnam(sys_get_temp_dir(), 'oc-tsa-test-');
        if ($path === false) {
            throw new RuntimeException('no se pudo crear un fichero temporal');
        }
        file_put_contents($path, $stdin);

        try {
            $process = proc_open(
                array_map(static fn (string $part): string => $part === '%FILE%' ? $path : $part, $command),
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['PATH' => getenv('PATH') ?: '/usr/local/bin:/usr/bin:/bin'],
            );
            if (! is_resource($process)) {
                throw new RuntimeException('no se pudo ejecutar ' . $command[0]);
            }

            $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($process), (string) $output];
        } finally {
            @unlink($path);
        }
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
