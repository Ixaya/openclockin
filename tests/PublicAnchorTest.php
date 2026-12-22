<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Anchor\AnchorProof;
use OpenClockIn\Anchor\AnchorStore;
use OpenClockIn\Anchor\OtsProof;
use OpenClockIn\Anchor\SealLevel;
use OpenClockIn\ChainVerifier;
use OpenClockIn\EvidenceReceipt;
use OpenClockIn\Ledger;
use OpenClockIn\Seal\ProviderRefused;
use OpenClockIn\Seal\ProviderRegistry;
use OpenClockIn\Tests\Support\OtsFixture;
use PDOException;

/**
 * El anclaje público visto desde la evidencia: qué declara el recibo, qué verifica y qué no.
 *
 * Estos casos son los criterios de la tarjeta, uno por uno, y el que más importa es el de la
 * frase: un recibo de una marca anclada tiene que decir **qué nivel** tiene y que **no** es una
 * constancia NOM-151. Si esa frase desaparece, el producto está diciendo algo que no es.
 */
final class PublicAnchorTest extends LedgerTestCase
{
    public function testTheReceiptOfAnAnchoredMarkStatesItsLevelAndSaysItIsNotNom151(): void
    {
        $punchUid = $this->anchoredPunch();

        $document = $this->receiptDocument($punchUid);

        self::assertCount(1, $document['anchors']);
        self::assertSame('public_anchor', $document['anchors'][0]['level']);
        self::assertSame('opentimestamps', $document['anchors'][0]['kind']);
        self::assertSame('pending', $document['anchors'][0]['state']);
        self::assertStringContainsStringIgnoringCase('anclaje público', (string) $document['anchors'][0]['statement']);
        self::assertStringContainsString('no es una constancia NOM-151', (string) $document['anchors'][0]['statement']);

        // Y el sello no existe: esta marca no tiene PSC.
        self::assertNull($document['seal']);
    }

    /**
     * Criterio: `grep -i 'NOM-151'` sobre el recibo de una marca sin PSC no puede encontrar
     * ninguna afirmación de que el anclaje lo sea. La única aparición permitida es la que lo
     * niega.
     */
    public function testEveryMentionOfNom151InTheReceiptIsADisclaimerAndNeverAClaim(): void
    {
        $json = $this->receiptJson($this->anchoredPunch());

        $mentions = substr_count(strtoupper($json), 'NOM-151');
        $disclaimers = substr_count($json, 'no es una constancia NOM-151');

        self::assertSame($disclaimers, $mentions, 'toda mención a NOM-151 tiene que ser la que lo niega');
        self::assertGreaterThan(0, $disclaimers);

        foreach (['constancia de conservación NOM-151', 'cumplimiento', 'certificado NOM-151'] as $forbidden) {
            self::assertStringNotContainsStringIgnoringCase($forbidden, $json, 'un anclaje público no es «' . $forbidden . '»');
        }
    }

    public function testAMarkWithASealAndAnAnchorShowsBothProofsWithTheirOwnLevels(): void
    {
        $punchUid = $this->anchoredPunch();
        $this->insertTestSeal($punchUid, 'test');

        $document = $this->receiptDocument($punchUid);

        self::assertNotNull($document['seal']);
        self::assertSame('test', $document['seal']['level'], 'el token es de una TSA de pruebas y así se declara');
        self::assertCount(1, $document['anchors']);
        self::assertSame('public_anchor', $document['anchors'][0]['level']);

        $report = (new ChainVerifier(null))->verifyDocument($document);
        self::assertSame('test', $report['seal']['level']);
        self::assertCount(1, $report['anchors']);
        self::assertSame('public_anchor', $report['anchors'][0]['level']);
        self::assertSame('pending', $report['anchors'][0]['state']);
    }

    public function testTheSealTravelsWithThePhraseOfItsLevelAndStillExplainsItselfWithoutIt(): void
    {
        $punchUid = $this->anchoredPunch();
        $this->insertTestSeal($punchUid, 'test');

        $document = $this->receiptDocument($punchUid);
        $verifier = new ChainVerifier(null);

        self::assertSame(SealLevel::statement('test'), $document['seal']['statement'], 'el sello viaja con la frase de su nivel, no sólo con el código');
        self::assertStringContainsString('no debe usarse como prueba', $document['seal']['statement']);

        $report = $verifier->verifyDocument($document);
        self::assertSame(SealLevel::statement('test'), $report['seal']['statement']);
        $verdict = EvidenceReceipt::verdictOf($report);

        // Un recibo emitido antes de que el sello llevara la frase sigue verificándose y sigue
        // explicándose: se recupera del nivel. El campo es aditivo, no cambia el veredicto.
        $old = $document;
        unset($old['seal']['statement']);
        $oldReport = $verifier->verifyDocument($old);

        self::assertSame(SealLevel::statement('test'), $oldReport['seal']['statement'], 'el nivel basta para recuperar la frase');
        self::assertSame($verdict, EvidenceReceipt::verdictOf($oldReport), 'un recibo viejo no cambia de veredicto');
    }

    /** Criterio: en la prueba no viaja ningún dato de la persona; sólo la huella. */
    public function testTheAnchoredProofCarriesTheDigestAndNoWorkerDataAtAll(): void
    {
        $pdo = $this->database->pdo();
        $punchUid = $this->anchoredPunch();

        $statement = $pdo->prepare('SELECT encode(proof, \'base64\') AS proof, encode(digest, \'hex\') AS digest FROM anchor WHERE punch_uid = :uid');
        $statement->execute([':uid' => $punchUid]);
        $row = $statement->fetch();

        $proof = (string) base64_decode((string) $row['proof'], true);

        self::assertSame($row['digest'], hash('sha256', $this->canonicalOf($punchUid)), 'se ancla la huella del documento canónico');
        self::assertSame($row['digest'], OtsProof::parse($proof)->digestHex());

        foreach (['EMP-001', 'MTY-01', 'Trabajadora', 'Trabajadora de Prueba', $punchUid, 'occurred_at'] as $personal) {
            self::assertStringNotContainsString($personal, $proof, 'en la prueba no puede viajar «' . $personal . '»');
        }
    }

    public function testAConfirmedAnchorWithoutItsBlockHeaderLeavesTheReceiptUnverifiedAndNeverVerified(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($uid));

        $digest = $this->canonicalHashOf($uid);
        $fixture = OtsFixture::confirmed((string) hex2bin($digest));

        // Confirmada y sin cabecera: es lo que pasaría si alguien perdiera el `headers` al copiar
        // el paquete. El veredicto no puede ser «verificado».
        (new AnchorStore($pdo))->record($uid, AnchorProof::confirmed(
            'ots-demo',
            'opentimestamps',
            $digest,
            $fixture['proof'],
            '2025-12-17T19:33:20Z',
            [],
        ));

        $document = json_decode($this->receiptJson($uid), true, 512, JSON_THROW_ON_ERROR);
        $report = (new ChainVerifier(null))->verifyDocument($document);

        self::assertSame('unverified', $report['anchors'][0]['state']);
        self::assertSame(EvidenceReceipt::UNVERIFIED, EvidenceReceipt::verdictOf($report));
        self::assertSame(2, EvidenceReceipt::exitCodeOf(EvidenceReceipt::verdictOf($report)));
    }

    public function testAConfirmedAnchorWithItsHeaderVerifiesOfflineFromTheReceiptAlone(): void
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($uid));

        $digest = $this->canonicalHashOf($uid);
        $fixture = OtsFixture::confirmed((string) hex2bin($digest));

        (new AnchorStore($pdo))->record($uid, AnchorProof::confirmed(
            'ots-demo',
            'opentimestamps',
            $digest,
            $fixture['proof'],
            '2025-12-17T19:33:20Z',
            [$fixture['height'] => $fixture['header']],
            'bloque de prueba con su cabecera',
        ));

        $document = json_decode($this->receiptJson($uid), true, 512, JSON_THROW_ON_ERROR);

        // Verificación sin base y sin red: sólo el paquete.
        $report = (new ChainVerifier(null))->verifyDocument($document);

        self::assertSame('confirmed', $report['anchors'][0]['state']);
        self::assertSame('2025-12-17T19:33:20Z', $report['anchors'][0]['attested_at']);
        self::assertSame(EvidenceReceipt::VERIFIED, EvidenceReceipt::verdictOf($report));
    }

    public function testTheAnchorRowCannotAnchorAHashThatIsNotTheMarksHash(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $uid = $this->newUid();
        $ledger->appendPunch($this->punch($uid));

        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('anchor.digest no es el record_hash');

        (new AnchorStore($pdo))->record($uid, AnchorProof::pending(
            'ots',
            'opentimestamps',
            str_repeat('ab', 32),
            (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true),
        ));
    }

    public function testAnAnchorIsEvidenceAndCannotBeUpdated(): void
    {
        $pdo = $this->database->pdo();
        $punchUid = $this->anchoredPunch();

        $this->expectException(PDOException::class);

        $pdo->prepare('UPDATE anchor SET state = \'confirmed\' WHERE punch_uid = :uid')->execute([':uid' => $punchUid]);
    }

    public function testTheLevelOfAProviderComesFromItsKindAndEnvironmentAndNotFromAColumn(): void
    {
        self::assertSame('psc_nom151', ProviderRegistry::levelOf(['kind' => 'rfc3161', 'environment' => 'production']));
        self::assertSame('test', ProviderRegistry::levelOf(['kind' => 'rfc3161', 'environment' => 'test']));
        self::assertSame('public_anchor', ProviderRegistry::levelOf(['kind' => 'opentimestamps', 'environment' => 'production']));
        self::assertSame('public_anchor', ProviderRegistry::levelOf(['kind' => 'transparency_log', 'environment' => 'production']));
    }

    public function testAPublicAnchorIsNotActivatedWithoutTheWrittenConfirmation(): void
    {
        $registry = ProviderRegistry::fromEnvironment($this->database->pdo());
        $registry->register($this->anchorFields());

        $this->expectException(ProviderRefused::class);
        $this->expectExceptionMessage('PUBLICAR');

        $registry->activatePublicAnchor('ots-demo', '');
    }

    public function testAPublicAnchorIsActivatedWithTheWordAndCoexistsWithThePsc(): void
    {
        $pdo = $this->database->pdo();
        $registry = ProviderRegistry::fromEnvironment($pdo);

        $registry->register($this->pscFields());
        $registry->activate('psc-alpha');
        $registry->register($this->anchorFields());
        $registry->activatePublicAnchor('ots-demo', ProviderRegistry::ANCHOR_CONFIRMATION);

        $kinds = array_map(
            static fn ($provider): string => $provider->kind(),
            $registry->witnesses(),
        );

        self::assertSame(['rfc3161', 'opentimestamps'], $kinds, 'el PSC y el anclaje conviven: eso es la defensa en profundidad');
        self::assertSame('psc-alpha', $registry->activeRow()['code'] ?? null, 'activeOrNull sigue siendo el PSC');
    }

    public function testThePscDoorRefusesToActivateAnAnchor(): void
    {
        $registry = ProviderRegistry::fromEnvironment($this->database->pdo());
        $registry->register($this->anchorFields());

        $this->expectException(ProviderRefused::class);
        $this->expectExceptionMessage('no se activa desde aquí');

        $registry->activate('ots-demo');
    }

    public function testTheHealthEndpointKeepsThePscAsTheProviderAndTheAnchorsApart(): void
    {
        $registry = ProviderRegistry::fromEnvironment($this->database->pdo());
        $registry->register($this->pscFields());
        $registry->activate('psc-alpha');
        $registry->register($this->anchorFields());
        $registry->activatePublicAnchor('ots-demo', ProviderRegistry::ANCHOR_CONFIRMATION);

        $app = new \OpenClockIn\Http\App($this->database->pdo());
        /** @var array<string, mixed> $payload */
        $payload = json_decode($app->handle(new \OpenClockIn\Http\Request('GET', '/salud'))->body, true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('psc-alpha', $payload['sellado']['provider']['code'], 'el «proveedor» de /salud es el PSC');
        self::assertSame('public_anchor', $payload['sellado']['anchor_providers'][0]['level']);
        self::assertSame('opentimestamps', $payload['sellado']['anchor_providers'][0]['kind']);
        self::assertSame(0, $payload['sellado']['anchors']['punches'], 'sin marcas todavía');
    }

    public function testAnAnchorCannotBorrowTheIdentityOfAnAccreditedProvider(): void
    {
        $registry = ProviderRegistry::fromEnvironment($this->database->pdo());

        $this->expectException(ProviderRefused::class);
        $this->expectExceptionMessage('no es un PSC');

        $registry->register(array_merge($this->anchorFields(), ['dof_accredited_on' => '2024-05-01']));
    }

    // ------------------------------------------------------------------ ayudantes

    /**
     * Una marca con su prueba de anclaje real (el `.ots` de un calendario público, pendiente), en
     * la base. La prueba se guarda tal cual: la huella tiene que ser la de la marca, y lo es
     * porque se toma de su `record_hash`.
     */
    private function anchoredPunch(): string
    {
        $pdo = $this->database->pdo();
        $uid = $this->newUid();
        (new Ledger($pdo))->appendPunch($this->punch($uid));

        $digest = $this->canonicalHashOf($uid);
        $proof = $this->proofFor($digest);

        $stored = (new AnchorStore($pdo))->record($uid, AnchorProof::pending('ots-demo', 'opentimestamps', $digest, $proof));
        self::assertNotNull($stored, 'la prueba se guarda');

        return $uid;
    }

    private function canonicalHashOf(string $punchUid): string
    {
        return hash('sha256', $this->canonicalOf($punchUid));
    }

    private function canonicalOf(string $punchUid): string
    {
        $statement = $this->database->pdo()->prepare('SELECT canonical FROM punch WHERE uid = :uid');
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }

    /** Un `.ots` con la huella pedida: se toma el vector real y se le cambia la huella. */
    private function proofFor(string $digestHex): string
    {
        $real = (string) base64_decode(OtsFixture::REAL_PROOF_BASE64, true);

        return OtsProof::MAGIC . chr(OtsProof::VERSION) . OtsProof::HASH_OP_SHA256 . (string) hex2bin($digestHex) . substr($real, 65);
    }

    private function receiptDocument(string $punchUid): array
    {
        return json_decode($this->receiptJson($punchUid), true, 512, JSON_THROW_ON_ERROR);
    }

    private function receiptJson(string $punchUid): string
    {
        $ledger = new Ledger($this->database->pdo());
        $ledger->issueEvidenceBundle($punchUid);

        $statement = $this->database->pdo()->prepare(
            'SELECT canonical FROM evidence_bundle WHERE punch_uid = :uid ORDER BY generated_at DESC LIMIT 1'
        );
        $statement->execute([':uid' => $punchUid]);

        return (string) $statement->fetchColumn();
    }

    private function insertTestSeal(string $punchUid, string $level): void
    {
        $token = str_repeat("\x30\x03\x02\x01\x01", 40);

        $statement = $this->database->pdo()->prepare(
            'INSERT INTO seal (punch_uid, message_imprint, policy_oid, serial_number, gen_time, token, token_sha256, level)
             VALUES (:punch, decode(:imprint, \'hex\'), \'1.2.3.4.1\', \'42\', now(), decode(:token, \'hex\'), decode(:sha, \'hex\'), :level)'
        );
        $statement->execute([
            ':punch' => $punchUid,
            ':imprint' => $this->canonicalHashOf($punchUid),
            ':token' => bin2hex($token),
            ':sha' => hash('sha256', $token),
            ':level' => $level,
        ]);
    }

    /** @return array<string, mixed> */
    private function anchorFields(): array
    {
        return [
            'code' => 'ots-demo',
            'kind' => 'opentimestamps',
            'name' => 'OpenTimestamps (calendario de pruebas)',
            'environment' => 'production',
            'endpoint' => 'https://a.pool.opentimestamps.org',
            'timeout_seconds' => 20,
        ];
    }

    /** @return array<string, mixed> */
    private function pscFields(): array
    {
        return [
            'code' => 'psc-alpha',
            'psc_code' => 'psc-alpha',
            'kind' => 'rfc3161',
            'name' => 'PSC alpha (pruebas)',
            'legal_name' => 'PSC Alpha SA de CV',
            'environment' => 'test',
            'endpoint' => 'http://127.0.0.1:9/tst',
            'timeout_seconds' => 10,
        ];
    }

    /** @param array<string, mixed> $record */
    private function canonicalFromRecord(array $record): string
    {
        return \OpenClockIn\CanonicalJson::encode([
            'kind' => $record['kind'],
            'occurred_at' => $record['occurred_at'],
            'origin' => $record['origin'],
            'punch_uid' => $record['punch_uid'],
            'shift_date' => $record['shift_date'],
            'site_code' => $record['site_code'],
            'worker_code' => $record['worker_code'],
        ]);
    }
}
