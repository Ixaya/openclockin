<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeImmutable;
use InvalidArgumentException;
use OpenClockIn\Anchor\AnchorStore;
use OpenClockIn\Anchor\SealLevel;
use OpenClockIn\Seal\SealQueue;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Escritura del registro. Sólo hay INSERT: no existe ningún método que actualice o
 * borre una marca, porque la base tampoco lo permitiría.
 */
final class Ledger
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly PunchCanonicalizer $canonicalizer = new PunchCanonicalizer(),
    ) {
    }

    /** Devuelve el hash (hex) de la marca guardada. */
    public function appendPunch(PunchRecord $record): string
    {
        $canonical = $this->canonicalizer->punch($record);
        $hashHex = hash('sha256', $canonical);

        $workerId = $this->idFor('worker', $record->workerCode);
        $siteId = $this->idFor('site', $record->siteCode);
        $shiftId = $this->activeShiftId($workerId, $record->shiftDate);

        $statement = $this->pdo->prepare(
            'INSERT INTO punch
                 (uid, worker_id, site_id, shift_id, shift_date, kind, occurred_at, origin, supersedes_uid, canonical, record_hash)
             VALUES
                 (:uid, :worker_id, :site_id, :shift_id, :shift_date, :kind, :occurred_at, :origin, :supersedes_uid, :canonical, decode(:record_hash, \'hex\'))'
        );
        $statement->execute([
            ':uid' => $record->uid,
            ':worker_id' => $workerId,
            ':site_id' => $siteId,
            ':shift_id' => $shiftId,
            ':shift_date' => $record->shiftDate,
            ':kind' => $record->kind,
            ':occurred_at' => Instant::toDb($record->occurredAt),
            ':origin' => $record->origin,
            ':supersedes_uid' => $record->supersedesUid,
            ':canonical' => $canonical,
            ':record_hash' => $hashHex,
        ]);

        // La cola de sellado nace con la marca y en su misma transacción: si la marca entra y
        // esto no, nadie se acordaría de sellarla y la evidencia quedaría incompleta para
        // siempre (el libro es append-only y no se puede arreglar a mano).
        SealQueue::schedule($this->pdo, $record->uid);

        return $hashHex;
    }

    /**
     * Corrige una marca: guarda la marca nueva y la fila de corrección, en una sola
     * transacción. La marca corregida no se toca en ningún momento.
     *
     * Devuelve el hash (hex) de la corrección.
     */
    public function correctPunch(
        PunchRecord $replacement,
        string $correctionUid,
        string $author,
        string $reason,
        DateTimeImmutable $correctedAt,
    ): string {
        if ($replacement->supersedesUid === null) {
            throw new InvalidArgumentException(
                'Para corregir, la marca nueva debe declarar supersedesUid = marca corregida'
            );
        }

        $original = $this->punchRow($replacement->supersedesUid);
        if ($original === null) {
            throw new RuntimeException('La marca a corregir no existe: ' . $replacement->supersedesUid);
        }
        if ($original['worker_code'] !== $replacement->workerCode
            || $original['site_code'] !== $replacement->siteCode) {
            throw new InvalidArgumentException(
                'Una corrección no puede cambiar de trabajador ni de centro de trabajo'
            );
        }

        $correction = new CorrectionRecord(
            $correctionUid,
            $replacement->supersedesUid,
            $replacement->uid,
            $original['record_hash'],
            $author,
            $reason,
            $correctedAt,
        );
        $canonical = $this->canonicalizer->correction($correction);
        $hashHex = hash('sha256', $canonical);

        $this->pdo->beginTransaction();
        try {
            $this->appendPunch($replacement);
            $statement = $this->pdo->prepare(
                'INSERT INTO punch_correction
                     (uid, corrects_uid, replaces_uid, corrects_hash, author, reason, corrected_at, canonical, record_hash)
                 VALUES
                     (:uid, :corrects_uid, :replaces_uid, decode(:corrects_hash, \'hex\'), :author, :reason, :corrected_at, :canonical, decode(:record_hash, \'hex\'))'
            );
            $statement->execute([
                ':uid' => $correction->uid,
                ':corrects_uid' => $correction->correctsPunchUid,
                ':replaces_uid' => $correction->replacesPunchUid,
                ':corrects_hash' => $correction->correctsHashHex,
                ':author' => $correction->author,
                ':reason' => $correction->reason,
                ':corrected_at' => Instant::toDb($correction->correctedAt),
                ':canonical' => $canonical,
                ':record_hash' => $hashHex,
            ]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return $hashHex;
    }

    public function recordSeal(SealRecord $seal): void
    {
        $statement = $this->pdo->prepare(
            'INSERT INTO seal
                 (punch_uid, message_imprint, hash_algorithm, policy_oid, serial_number, gen_time, tsa_subject, token, token_sha256,
                  provider_code, ca_chain_pem, ca_chain_sha256, level)
             VALUES
                 (:punch_uid, decode(:imprint, \'hex\'), \'sha256\', :policy_oid, :serial_number, :gen_time, :tsa_subject, decode(:token, \'hex\'), decode(:token_sha256, \'hex\'),
                  :provider_code, :ca_chain_pem, decode(:ca_chain_sha256, \'hex\'), :level)'
        );
        $statement->bindValue(':punch_uid', $seal->punchUid);
        $statement->bindValue(':imprint', $seal->messageImprintHex);
        $statement->bindValue(':policy_oid', $seal->policyOid);
        $statement->bindValue(':serial_number', $seal->serialNumber);
        $statement->bindValue(':gen_time', Instant::toDb($seal->genTime));
        $statement->bindValue(':tsa_subject', $seal->tsaSubject);
        $statement->bindValue(':token', bin2hex($seal->tokenDer));
        $statement->bindValue(':token_sha256', hash('sha256', $seal->tokenDer));
        // El nivel viaja con la constancia: es lo que impide que un token de una TSA de pruebas se
        // presente años después como constancia NOM-151.
        $statement->bindValue(':level', $seal->level ?? SealLevel::PSC_NOM151);
        // La cadena del proveedor se guarda CON la constancia: es lo que permite verificarla
        // dentro de dos años, cuando la instancia ya selle con otro PSC.
        $statement->bindValue(':provider_code', $seal->providerCode);
        $statement->bindValue(':ca_chain_pem', $seal->caChainPem);
        $statement->bindValue(
            ':ca_chain_sha256',
            $seal->caChainPem === null ? null : hash('sha256', $seal->caChainPem),
        );
        $statement->execute();
    }

    /**
     * Refrendo (A.4.2.f): sella de nuevo la constancia anterior para extender la
     * conservación. La huella refrendada es el SHA-256 del token ya emitido.
     */
    public function recordSealRefresh(
        string $sealUid,
        string $tokenDer,
        string $policyOid,
        string $serialNumber,
        DateTimeImmutable $genTime,
    ): void {
        $row = $this->one(
            'SELECT uid, encode(token_sha256, \'hex\') AS token_sha256 FROM seal WHERE uid = :uid',
            [':uid' => $sealUid],
        );
        if ($row === null) {
            throw new RuntimeException('La constancia a refrendar no existe: ' . $sealUid);
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO seal_refresh
                 (seal_uid, message_imprint, policy_oid, serial_number, gen_time, token, token_sha256)
             VALUES
                 (:seal_uid, decode(:imprint, \'hex\'), :policy_oid, :serial_number, :gen_time, decode(:token, \'hex\'), decode(:token_sha256, \'hex\'))'
        );
        $statement->bindValue(':seal_uid', $sealUid);
        $statement->bindValue(':imprint', $row['token_sha256']);
        $statement->bindValue(':policy_oid', $policyOid);
        $statement->bindValue(':serial_number', $serialNumber);
        $statement->bindValue(':gen_time', Instant::toDb($genTime));
        $statement->bindValue(':token', bin2hex($tokenDer));
        $statement->bindValue(':token_sha256', hash('sha256', $tokenDer));
        $statement->execute();
    }

    /**
     * Arma el paquete de evidencia de una marca (documento canónico, hash, sello y
     * refrendos) y lo registra. El paquete queda inmutable como todo lo demás.
     *
     * El paquete es lo que se descarga y lo que verifica `bin/verify-receipt` sin base y
     * sin red, así que se basta a sí mismo: lleva el documento canónico **tal cual** se
     * hasheó, sus datos repetidos en claro (para que el recibo se pueda leer) y los dos
     * instantes con lo que acredita cada uno (ver `EvidenceReceipt::ATTESTED`).
     *
     * @return array{uid: string, sha256: string, canonical: string}
     */
    public function issueEvidenceBundle(string $punchUid, string $formatVersion = 'openclockin/evidence/v1'): array
    {
        $punch = $this->one(
            'SELECT p.uid, p.canonical, encode(p.record_hash, \'hex\') AS record_hash,
                    p.kind, p.origin, to_char(p.shift_date, \'YYYY-MM-DD\') AS shift_date,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at,
                    w.code AS worker_code, s.code AS site_code
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
              WHERE p.uid = :uid',
            [':uid' => $punchUid],
        );
        if ($punch === null) {
            throw new RuntimeException('La marca no existe: ' . $punchUid);
        }

        $seal = $this->one(
            'SELECT uid, policy_oid, serial_number, gen_time, tsa_subject, level,
                    encode(message_imprint, \'hex\') AS message_imprint,
                    encode(token_sha256, \'hex\') AS token_sha256, encode(token, \'base64\') AS token_b64
               FROM seal WHERE punch_uid = :uid',
            [':uid' => $punchUid],
        );
        $refreshes = $this->all(
            'SELECT r.uid, r.policy_oid, r.serial_number, r.gen_time,
                    encode(r.message_imprint, \'hex\') AS message_imprint,
                    encode(r.token_sha256, \'hex\') AS token_sha256, encode(r.token, \'base64\') AS token_b64
               FROM seal_refresh r JOIN seal s ON s.uid = r.seal_uid
              WHERE s.punch_uid = :uid ORDER BY r.gen_time, r.uid',
            [':uid' => $punchUid],
        );
        $corrections = $this->all(
            'SELECT uid, corrects_uid, replaces_uid, encode(corrects_hash, \'hex\') AS corrects_hash,
                    author, reason, canonical, encode(record_hash, \'hex\') AS record_hash
               FROM punch_correction WHERE corrects_uid = :uid',
            [':uid' => $punchUid],
        );

        // Las pruebas de anclaje público de esta marca: una por tercero, la última de cada uno.
        // Van con su nivel y su frase, para que el recibo no pueda decir «sellada» a secas.
        $anchors = (new AnchorStore($this->pdo))->latestForPunch($punchUid);

        // Si la marca se capturó sin red, el recibo lo declara: hora original, desvío del
        // reloj y hora de incorporación. Un registro alternativo no se presenta como uno en
        // línea ni aunque su hash y su sello sean igual de válidos.
        $alternative = (new Alternativa($this->pdo))->deMarca($punchUid);

        // El sello viaja con su nivel **y con su frase**: un recibo se lee años después y
        // `level: psc_nom151` solo no dice qué significa. La frase sale del catálogo
        // (`SealLevel::statement`), que es la única copia del texto: si el abogado cambia la
        // redacción, cambia aquí y en los anclajes a la vez. Cuando el nivel tiene algo que
        // negar (un sello propio no es una constancia), el recibo lleva además la nota.
        $sealBlock = null;
        if ($seal !== null) {
            $sealBlock = [
                'gen_time' => Instant::toCanonical(Instant::fromPg($seal['gen_time'])),
                'level' => $seal['level'],
                'message_imprint' => $seal['message_imprint'],
                'policy_oid' => $seal['policy_oid'],
                'serial_number' => $seal['serial_number'],
                'statement' => SealLevel::statement($seal['level']),
                'token' => $seal['token_b64'],
                'token_sha256' => $seal['token_sha256'],
                'tsa_subject' => $seal['tsa_subject'],
                'uid' => $seal['uid'],
            ];

            $note = SealLevel::note((string) $seal['level']);
            if ($note !== '') {
                $sealBlock['level_note'] = $note;
            }
        }

        $document = [
            'attests' => EvidenceReceipt::ATTESTED,
            'canon' => $formatVersion,
            'record' => [
                'canonical' => $punch['canonical'],
                'kind' => $punch['kind'],
                'occurred_at' => $punch['occurred_at'],
                'origin' => $punch['origin'],
                'punch_uid' => $punch['uid'],
                'sha256' => $punch['record_hash'],
                'shift_date' => $punch['shift_date'],
                'site_code' => $punch['site_code'],
                'worker_code' => $punch['worker_code'],
            ],
            'seal' => $sealBlock,
            'seal_refreshes' => array_map(static fn (array $r): array => [
                'gen_time' => Instant::toCanonical(Instant::fromPg($r['gen_time'])),
                'message_imprint' => $r['message_imprint'],
                'policy_oid' => $r['policy_oid'],
                'serial_number' => $r['serial_number'],
                'token' => $r['token_b64'],
                'token_sha256' => $r['token_sha256'],
                'uid' => $r['uid'],
            ], $refreshes),
            'anchors' => array_map(static fn (array $a): array => [
                'anchored_at' => $a['anchored_at'],
                'attested_at' => $a['attested_at'],
                'detail' => $a['detail'],
                'digest' => $a['digest'],
                'headers' => (object) $a['headers'],
                'kind' => $a['kind'],
                'level' => $a['level'],
                'note' => SealLevel::receiptNote(),
                'proof' => $a['proof_b64'],
                'proof_sha256' => $a['proof_sha256'],
                'provider_code' => $a['provider_code'],
                'state' => $a['state'],
                'statement' => SealLevel::statement((string) $a['level']),
                'uid' => $a['uid'],
            ], $anchors),
            'corrections' => array_map(static fn (array $c): array => [
                'author' => $c['author'],
                'canonical' => $c['canonical'],
                'corrects_uid' => $c['corrects_uid'],
                'reason' => $c['reason'],
                'record_sha256' => $c['record_hash'],
                'replaces_uid' => $c['replaces_uid'],
                'supersedes_hash' => $c['corrects_hash'],
                'uid' => $c['uid'],
            ], $corrections),
        ];

        if ($alternative !== null) {
            $document['record']['alternative'] = [
                'captured_at' => $alternative['captured_at'],
                'clock_offset_seconds' => $alternative['clock_offset_seconds'],
                'clock_reference_at' => $alternative['clock_reference_at'],
                'event_uid' => $alternative['event_uid'],
                'incorporated_at' => $alternative['incorporated_at'],
                'source' => $alternative['source'],
                'terminal_code' => $alternative['terminal_code'],
            ];
        }

        $canonical = CanonicalJson::encode($document);
        $bundleUid = Uuid::v4();
        $statement = $this->pdo->prepare(
            'INSERT INTO evidence_bundle (uid, punch_uid, format_version, canonical, bundle_sha256)
             VALUES (:uid, :punch_uid, :format_version, :canonical, decode(:bundle_sha256, \'hex\'))'
        );
        $statement->execute([
            ':uid' => $bundleUid,
            ':punch_uid' => $punchUid,
            ':format_version' => $formatVersion,
            ':canonical' => $canonical,
            ':bundle_sha256' => hash('sha256', $canonical),
        ]);

        return ['uid' => $bundleUid, 'sha256' => hash('sha256', $canonical), 'canonical' => $canonical];
    }

    /** @return array<string, string>|null */
    public function punchRow(string $uid): ?array
    {
        return $this->one(
            'SELECT p.uid, w.code AS worker_code, s.code AS site_code, p.kind,
                    p.origin, p.supersedes_uid, p.canonical,
                    encode(p.record_hash, \'hex\') AS record_hash,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at_canon
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
              WHERE p.uid = :uid',
            [':uid' => $uid],
        );
    }

    private function idFor(string $table, string $code): string
    {
        if (! in_array($table, ['worker', 'site'], true)) {
            throw new RuntimeException('Tabla no permitida: ' . $table);
        }
        $row = $this->one(sprintf('SELECT uid FROM %s WHERE code = :code', $table), [':code' => $code]);
        if ($row === null) {
            throw new RuntimeException(sprintf('%s inexistente con código "%s"', $table, $code));
        }

        return $row['uid'];
    }

    private function activeShiftId(string $workerId, string $workDate): ?string
    {
        $row = $this->one(
            'SELECT uid FROM shift WHERE worker_id = :worker_id AND work_date = :work_date
              ORDER BY opened_at DESC LIMIT 1',
            [':worker_id' => $workerId, ':work_date' => $workDate],
        );

        return $row['uid'] ?? null;
    }

    /** @param array<string, mixed> $parameters @return array<string, string>|null */
    private function one(string $sql, array $parameters): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /** @param array<string, mixed> $parameters @return list<array<string, string>> */
    private function all(string $sql, array $parameters): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }
}
