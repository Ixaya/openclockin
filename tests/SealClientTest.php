<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\OpensslTimestamp;
use OpenClockIn\Seal\FixtureTransport;
use OpenClockIn\Seal\SealClient;
use OpenClockIn\Seal\TimestampTransport;
use OpenClockIn\Tests\Support\LocalTsa;
use OpenClockIn\Tests\Support\ScriptedTransport;
use OpenClockIn\Tests\Support\TimestampFixture;
use OpenClockIn\Timestamp\DerWriter;
use OpenClockIn\Timestamp\DigestAlgorithm;
use OpenClockIn\Timestamp\TimeStampRequest;
use PHPUnit\Framework\TestCase;

/**
 * La traducción de respuestas: qué se convierte en constancia, qué vuelve a la cola y qué
 * se manda a revisión humana.
 *
 * La regla que se fija aquí es la de la tarjeta: un `rejection` del PSC **no** es un error
 * fatal de la marca; la marca queda en cola. Sólo se manda a una persona cuando reintentar
 * no puede cambiar el resultado o cuando el token no compromete lo que se le pidió.
 */
final class SealClientTest extends TestCase
{
    private const PUNCH_UID = '3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f';

    public function testAGrantedTokenBecomesASealWithItsFiveFieldsAndVerifies(): void
    {
        $hash = hash('sha256', 'la marca que se sella');
        $outcome = $this->client()->seal(self::PUNCH_UID, $hash);

        self::assertTrue($outcome->isSealed(), 'salida: ' . $outcome->detail);

        $seal = $outcome->seal;
        self::assertNotNull($seal);
        self::assertSame(self::PUNCH_UID, $seal->punchUid);
        self::assertSame($hash, $seal->messageImprintHex, 'el sello compromete la huella de la marca');
        self::assertSame('1.2.3.4.1', $seal->policyOid, 'la política es la que dice el TSTInfo');
        self::assertNotSame('', $seal->serialNumber);
        self::assertSame(1, preg_match('/^[0-9]+$/', $seal->serialNumber), 'serialNumber decimal');
        self::assertLessThanOrEqual(5, abs(time() - $seal->genTime->getTimestamp()), 'genTime es de ahora');

        $verification = (new OpensslTimestamp(caFile: LocalTsa::caFile()))->verify($seal->tokenDer, $hash);
        self::assertSame('ok', $verification['status'], 'openssl acepta el token: ' . $verification['detail']);
    }

    public function testTheNonceThatWasSentComesBackInTheToken(): void
    {
        $hash = hash('sha256', 'marca con nonce fijo');
        $outcome = $this->client()->seal(self::PUNCH_UID, $hash, '987654321098765432');

        self::assertTrue($outcome->isSealed(), 'salida: ' . $outcome->detail);
        self::assertNotNull($outcome->seal);
    }

    public function testATokenForAnotherRequestIsNotASeal(): void
    {
        // El PSC contesta con un token perfectamente válido… de otra petición con la misma
        // huella. El nonce es lo que lo delata: sin comprobarlo, esa respuesta se guardaría.
        $hash = hash('sha256', 'misma huella, otra petición');
        $transport = ScriptedTransport::signingWith(function (string $request) use ($hash): string {
            $other = new TimeStampRequest((string) hex2bin($hash), null, DigestAlgorithm::Sha256, '111', true);

            return (new FixtureTransport(LocalTsa::directory()))->query($other->toDer());
        });

        $outcome = (new SealClient($transport))->seal(self::PUNCH_UID, $hash, '222');

        self::assertTrue($outcome->isReview(), 'un token de otra petición no se guarda');
        self::assertStringContainsString('nonce', $outcome->detail);
    }

    public function testATokenThatCommitsAnotherImprintIsNeverStored(): void
    {
        $hash = hash('sha256', 'la marca que se pidió');
        $transport = ScriptedTransport::signingWith(static function (): string {
            $other = new TimeStampRequest(
                (string) hex2bin(hash('sha256', 'otra marca')),
                null,
                DigestAlgorithm::Sha256,
                '555',
                true,
            );

            return (new FixtureTransport(LocalTsa::directory()))->query($other->toDer());
        });

        $outcome = (new SealClient($transport))->seal(self::PUNCH_UID, $hash, '555');

        self::assertTrue($outcome->isReview(), 'salida: ' . $outcome->detail);
        self::assertStringContainsString('otra huella', $outcome->detail);
    }

    public function testARejectionThatWontChangeIsSentToReview(): void
    {
        $rejection = file_get_contents(dirname(__DIR__) . '/fixtures/response-rejection-policy.der');
        self::assertIsString($rejection);

        $outcome = $this->client(transport: ScriptedTransport::returning($rejection))
            ->seal(self::PUNCH_UID, hash('sha256', 'rechazo por política'));

        self::assertTrue($outcome->isReview(), 'unacceptedPolicy no se arregla reintentando');
        self::assertStringContainsString('unacceptedPolicy', $outcome->detail);
    }

    public function testARejectionAboutTheClockLeavesTheMarkQueued(): void
    {
        // timeNotAvailable: el PSC está sin referencia de tiempo. Mañana sí.
        $outcome = $this->client(transport: ScriptedTransport::returning(self::rejection([14], 'sin reloj de referencia')))
            ->seal(self::PUNCH_UID, hash('sha256', 'rechazo pasajero'));

        self::assertTrue($outcome->isRetry(), 'salida: ' . $outcome->detail);
        self::assertStringContainsString('timeNotAvailable', $outcome->detail);
        self::assertNull($outcome->seal);
    }

    public function testASystemFailureAlsoLeavesTheMarkQueued(): void
    {
        $outcome = $this->client(transport: ScriptedTransport::returning(self::rejection([25])))
            ->seal(self::PUNCH_UID, hash('sha256', 'systemFailure'));

        self::assertTrue($outcome->isRetry(), 'salida: ' . $outcome->detail);
    }

    public function testAWaitingReplyIsRetried(): void
    {
        $waiting = DerWriter::sequence(DerWriter::sequence(DerWriter::integer(3)));

        $outcome = $this->client(transport: ScriptedTransport::returning($waiting))
            ->seal(self::PUNCH_UID, hash('sha256', 'en espera'));

        self::assertTrue($outcome->isRetry());
        self::assertStringContainsString('waiting', $outcome->detail);
    }

    public function testAGrantedWithoutTokenIsRetriedBecauseTheEvidenceIsNotThere(): void
    {
        $noToken = DerWriter::sequence(DerWriter::sequence(DerWriter::integer(0)));

        $outcome = $this->client(transport: ScriptedTransport::returning($noToken))
            ->seal(self::PUNCH_UID, hash('sha256', 'sin token'));

        self::assertTrue($outcome->isRetry(), 'salida: ' . $outcome->detail);
        self::assertStringContainsString('no mandó el token', $outcome->detail);
    }

    public function testBytesThatAreNotAResponseAreRetried(): void
    {
        $outcome = $this->client(transport: ScriptedTransport::returning('no soy un DER'))
            ->seal(self::PUNCH_UID, hash('sha256', 'basura'));

        self::assertTrue($outcome->isRetry());
        self::assertStringContainsString('no es un TimeStampResp', $outcome->detail);
    }

    public function testATransportFailureIsRetriedAndAPermanentOneNeedsAPerson(): void
    {
        $transient = $this->client(transport: ScriptedTransport::failing('conexión rechazada'))
            ->seal(self::PUNCH_UID, hash('sha256', 'red caída'));
        self::assertTrue($transient->isRetry(), 'salida: ' . $transient->detail);

        $permanent = $this->client(transport: ScriptedTransport::failing('el PSC no acepta SHA-256', true))
            ->seal(self::PUNCH_UID, hash('sha256', 'petición inválida'));
        self::assertTrue($permanent->isReview(), 'salida: ' . $permanent->detail);
    }

    /**
     * Si hay CA configurada, un token que openssl no acepta no se guarda: sería constancia
     * «emitida» sin que nadie pueda verificarla después.
     */
    public function testATokenThatOpensslRejectsIsNotStored(): void
    {
        $hash = hash('sha256', 'token de otra CA');
        $client = new SealClient(
            new FixtureTransport(LocalTsa::directory()),
            null,
            new OpensslTimestamp(caFile: TimestampFixture::caFile()),
        );

        $outcome = $client->seal(self::PUNCH_UID, $hash);

        self::assertTrue($outcome->isReview(), 'salida: ' . $outcome->detail);
        self::assertStringContainsString('openssl', $outcome->detail);
    }

    public function testAGarbageHashIsNeverSentToThePsc(): void
    {
        $transport = ScriptedTransport::returning('');
        $outcome = (new SealClient($transport))->seal(self::PUNCH_UID, 'no-es-un-hash');

        self::assertTrue($outcome->isReview());
        self::assertSame([], $transport->requests, 'ni se manda: no hay nada que sellar');
    }

    public function testAPolicyThatIsNotAnOidNeedsAPersonAndIsNotRetried(): void
    {
        $transport = ScriptedTransport::returning('');
        $outcome = (new SealClient($transport, '9.9.9'))->seal(self::PUNCH_UID, hash('sha256', 'política rota'));

        self::assertTrue($outcome->isReview(), 'salida: ' . $outcome->detail);
        self::assertStringContainsString('no se pudo construir la petición', $outcome->detail);
        self::assertSame([], $transport->requests);
    }

    private function client(?TimestampTransport $transport = null): SealClient
    {
        return new SealClient($transport ?? new FixtureTransport(LocalTsa::directory()), '1.2.3.4.1');
    }

    /**
     * Un TimeStampResp de rechazo con los `failInfo` que se le digan (posiciones RFC 3161).
     *
     * @param list<int> $bits
     */
    private static function rejection(array $bits, string $text = ''): string
    {
        $status = DerWriter::integer(2);

        if ($text !== '') {
            $status .= DerWriter::sequence(DerWriter::tlv(0x0C, $text));
        }

        $status .= DerWriter::bitStringFromBitPositions($bits);

        return DerWriter::sequence(DerWriter::sequence($status));
    }
}
