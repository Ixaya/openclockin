<?php

declare(strict_types=1);

namespace OpenClockIn;

use OpenClockIn\Anchor\AnchorProof;
use OpenClockIn\Anchor\MerkleProof;
use OpenClockIn\Anchor\OtsProof;
use OpenClockIn\Anchor\OtsVerifier;
use OpenClockIn\Anchor\SealLevel;
use OpenClockIn\Timestamp\TimestampException;
use OpenClockIn\Timestamp\TstInfo;
use PDO;
use RuntimeException;

/**
 * Verifica la cadena completa de una marca: documento canónico → hash → sello.
 *
 * Qué comprueba, en este orden:
 *   1. que el documento canónico guardado sea la forma canónica de su contenido
 *      (si alguien lo reescribió con otro codificador, se ve aquí);
 *   2. que el documento se pueda reconstruir desde las columnas de la fila y salga
 *      idéntico al guardado (marca ↔ documento);
 *   3. que SHA-256 del documento sea el record_hash guardado (documento ↔ hash);
 *   4. que la constancia tenga como huella ese mismo hash, y que el token, verificado
 *      por openssl, comprometa exactamente esa huella (hash ↔ sello);
 *   5. que los metadatos del sello (política, serial y genTime) se re-deriven del token y
 *      coincidan con las columnas: la firma cubre el token, no las columnas, así que una
 *      columna retocada deja la fila mintiendo aunque la firma siga siendo válida;
 *   6. que los refrendos refrenden el token anterior (A.4.2.f), no otra cosa, y que sus
 *      metadatos también salgan del token refrendado;
 *   7. que cada corrección apunte al hash de la marca que corrige (cadena lineal).
 *
 * Tiene dos entradas y un solo juego de comprobaciones:
 *   - `verifyAll()`, contra la base (lo que hace `bin/verify-chain`);
 *   - `verifyDocument()`, contra un paquete de evidencia descargado (lo que hace
 *     `bin/verify-receipt`), donde el paso 2 no existe porque no hay fila: en su lugar se
 *     comprueba que lo que el recibo **muestra** sea lo que dice el documento hasheado.
 */
final class ChainVerifier
{
    /** Sin PDO, sólo sirve para verificar documentos descargados. */
    public function __construct(
        private readonly ?PDO $pdo,
        private readonly PunchCanonicalizer $canonicalizer = new PunchCanonicalizer(),
        private readonly ?OpensslTimestamp $timestampAuthority = null,
    ) {
    }

    /**
     * @return array{
     *     punches: list<array<string, mixed>>,
     *     failures: list<string>,
     *     totals: array<string, int>
     * }
     */
    public function verifyAll(): array
    {
        $pdo = $this->pdo;
        if ($pdo === null) {
            throw new RuntimeException(
                'La verificación de la cadena necesita base de datos; un recibo descargado se verifica con verifyDocument()'
            );
        }

        $statement = $pdo->query(
            'SELECT p.uid, w.code AS worker_code, s.code AS site_code, p.kind, p.origin,
                    p.supersedes_uid, p.canonical, encode(p.record_hash, \'hex\') AS record_hash,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at_canon,
                    to_char(p.shift_date, \'YYYY-MM-DD\') AS shift_date
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
              ORDER BY p.occurred_at, p.uid'
        );

        $punches = [];
        $failures = [];

        foreach ($statement->fetchAll() as $row) {
            $punches[] = $this->verifyPunch($row, $failures);
        }

        $seals = (int) $pdo->query('SELECT count(*) FROM seal')->fetchColumn();
        $refreshes = (int) $pdo->query('SELECT count(*) FROM seal_refresh')->fetchColumn();
        $corrections = (int) $pdo->query('SELECT count(*) FROM punch_correction')->fetchColumn();

        return [
            'punches' => $punches,
            'failures' => $failures,
            'totals' => [
                'punches' => count($punches),
                'corrections' => $corrections,
                'seals' => $seals,
                'seal_refreshes' => $refreshes,
            ],
        ];
    }

    /**
     * Verifica un paquete de evidencia descargado (`openclockin/evidence/v1`) **sin base de
     * datos y sin red**: lo único externo que usa es `openssl`, y si no está o falta la CA
     * del PSC el sello sale «sin verificar», nunca «bueno».
     *
     * Devuelve el informe de una marca con la misma forma que `verifyAll()`, más la lista de
     * fallos de ese informe. El veredicto se decide fuera, en `EvidenceReceipt::verdictOf()`.
     *
     * Una diferencia consciente con la ruta de la base: aquí no hay fila que reconstruir, así
     * que el paso «el documento se reconstruye desde las columnas» se sustituye por «lo que el
     * recibo muestra es lo que dice el documento hasheado» (`documento·bloque`). Sin esa
     * comprobación, un paquete podría enseñar las 09:00 y comprometer un documento de las 12:00.
     *
     * @param array<string, mixed> $document
     * @return array<string, mixed>
     */
    public function verifyDocument(array $document): array
    {
        $checks = [];
        $record = $this->arrayField($document, 'record');
        $canonical = $this->stringField($record, 'canonical');
        $declaredHash = strtolower($this->stringField($record, 'sha256'));

        $canonicalOk = $canonical !== '' && CanonicalJson::isCanonical($canonical);
        $checks[] = $this->check(
            'documento·canónico',
            $canonicalOk,
            $canonicalOk ? 'documento canónico bien formado' : 'el documento canónico del recibo NO es canónico (o falta)',
        );

        $computedHash = hash('sha256', $canonical);
        $hashOk = $declaredHash !== '' && hash_equals($declaredHash, $computedHash);
        $checks[] = $this->check(
            'documento·hash',
            $hashOk,
            $hashOk
                ? 'sha256:' . $declaredHash
                : sprintf('el recibo declara %s y el documento da %s', $declaredHash === '' ? '(nada)' : $declaredHash, $computedHash),
        );

        $this->checkRecordBlock($record, $canonical, $checks);

        $sealDocument = $this->arrayField($document, 'seal') === [] ? null : $this->arrayField($document, 'seal');
        $sealReport = null;
        $refreshes = [];

        if ($sealDocument !== null) {
            $seal = $this->stampFields($sealDocument);
            $sealReport = $this->verifySeal($seal, $declaredHash, $checks);

            // El nivel viaja con la constancia: un token de una TSA de pruebas no se presenta
            // como constancia NOM-151, y el recibo tiene que poder decirlo años después.
            $level = $this->stringField($sealDocument, 'level');
            $sealReport['level'] = $level;
            $sealReport['level_note'] = in_array($level, SealLevel::ALL, true) ? SealLevel::note($level) : '';

            // Y viaja con su frase. Un recibo emitido antes de que el sello la llevara se
            // explica igual: se toma la del catálogo para su nivel, sin tocar el veredicto.
            $declared = $this->stringField($sealDocument, 'statement');
            $sealReport['statement'] = $declared !== ''
                ? $declared
                : (in_array($level, SealLevel::ALL, true) ? SealLevel::statement($level) : '');

            // El refrendo sella el token del sello (A.4.2.f), no la marca.
            foreach ($this->arrayField($document, 'seal_refreshes') as $refreshDocument) {
                if (! is_array($refreshDocument)) {
                    continue;
                }
                $refreshes[] = $this->verifyRefresh($this->stampFields($refreshDocument), $seal['token_sha256_hex'], $checks);
            }
        }

        $anchorReports = [];
        foreach ($this->arrayField($document, 'anchors') as $anchorDocument) {
            if (! is_array($anchorDocument)) {
                continue;
            }

            $anchorReports[] = $this->verifyAnchorDocument($anchorDocument, $declaredHash, $checks);
        }

        $correctionReport = null;
        foreach ($this->arrayField($document, 'corrections') as $correctionDocument) {
            if (! is_array($correctionDocument)) {
                continue;
            }
            $correctionReport = $this->verifyCorrectionDocument(
                $correctionDocument,
                $this->stringField($record, 'punch_uid'),
                $declaredHash,
                $checks,
            );
        }

        $failures = [];
        foreach ($checks as $check) {
            if ($check['ok'] !== true) {
                $failures[] = sprintf('%s: %s', $check['name'], $check['detail']);
            }
        }

        return [
            'uid' => $this->stringField($record, 'punch_uid'),
            'kind' => $this->stringField($record, 'kind'),
            'origin' => $this->stringField($record, 'origin'),
            'occurred_at' => $this->stringField($record, 'occurred_at'),
            'shift_date' => $this->stringField($record, 'shift_date'),
            'worker_code' => $this->stringField($record, 'worker_code'),
            'site_code' => $this->stringField($record, 'site_code'),
            'record_hash' => $declaredHash,
            'checks' => $checks,
            'seal' => $sealReport,
            'anchors' => $anchorReports,
            'seal_refreshes' => $refreshes,
            'correction' => $correctionReport,
            'failures' => $failures,
            'ok' => $failures === [],
        ];
    }

    /**
     * Verifica una prueba de anclaje público del recibo **sin base de datos y sin red**.
     *
     * Tres comprobaciones que no dependen de nadie y una que depende de la prueba:
     *
     *   · la huella anclada es la del documento (`ancla·huella`);
     *   · la prueba es la que se guardó (`ancla·prueba`, su sha256);
     *   · el nivel es `public_anchor` (`ancla·nivel`);
     *   · y la prueba se sostiene: para OpenTimestamps se recalcula el camino hasta el bloque y
     *     se comprueba su cabecera; para un registro de transparencia se recalcula la raíz del
     *     árbol. Si falta la cabecera, el estado es «sin verificar» y así se dice.
     *
     * @param array<string, mixed> $anchor
     * @param list<array<string, mixed>> $checks
     *
     * @return array<string, mixed>
     */
    private function verifyAnchorDocument(array $anchor, string $declaredHash, array &$checks): array
    {
        $level = $this->stringField($anchor, 'level');
        $kind = $this->stringField($anchor, 'kind');
        $state = $this->stringField($anchor, 'state');
        $digest = strtolower($this->stringField($anchor, 'digest'));
        $proofBase64 = $this->stringField($anchor, 'proof');
        $proofSha = strtolower($this->stringField($anchor, 'proof_sha256'));
        $attestedAt = $this->stringField($anchor, 'attested_at');

        $proof = $proofBase64 === '' ? false : base64_decode($proofBase64, true);

        $hashOk = $digest !== '' && hash_equals($declaredHash, $digest);
        $checks[] = $this->check(
            'ancla·huella',
            $hashOk,
            $hashOk
                ? 'la prueba ancla la huella del documento (' . $digest . ')'
                : sprintf('la prueba ancla «%s» y el documento dice «%s»', $digest, $declaredHash),
        );

        $proofOk = is_string($proof) && $proof !== '' && $proofSha !== ''
            && hash_equals($proofSha, hash('sha256', $proof));
        $checks[] = $this->check(
            'ancla·prueba',
            $proofOk,
            $proofOk
                ? 'la prueba es la que se guardó (sha256 ' . $proofSha . ')'
                : 'la prueba no corresponde a su sha256 o no viene',
        );

        $levelOk = $level === SealLevel::PUBLIC_ANCHOR;
        $checks[] = $this->check(
            'ancla·nivel',
            $levelOk,
            $levelOk
                ? SealLevel::statement(SealLevel::PUBLIC_ANCHOR)
                : sprintf('un anclaje público declara el nivel public_anchor, y este dice «%s»', $level),
        );

        $report = [
            'attested_at' => $attestedAt === '' ? null : $attestedAt,
            'declared_state' => $state,
            'detail' => '',
            'kind' => $kind,
            'level' => $level,
            'note' => $this->stringField($anchor, 'note'),
            'provider_code' => $this->stringField($anchor, 'provider_code'),
            'state' => $state,
            'statement' => $this->stringField($anchor, 'statement'),
            'uid' => $this->stringField($anchor, 'uid'),
        ];

        if (! $proofOk) {
            $report['detail'] = 'prueba ilegible';

            return $report;
        }

        if ($kind === 'opentimestamps') {
            return $this->verifyOtsAnchor((string) $proof, $digest, $anchor, $report, $checks);
        }

        if ($kind === 'transparency_log') {
            return $this->verifyLogAnchor((string) $proof, $digest, $report, $checks);
        }

        $checks[] = $this->check('ancla·prueba', false, 'tipo de anclaje desconocido: «' . $kind . '»');
        $report['detail'] = 'tipo de anclaje desconocido';

        return $report;
    }

    /**
     * @param array<string, mixed> $anchor
     * @param array<string, mixed> $report
     * @param list<array<string, mixed>> $checks
     *
     * @return array<string, mixed>
     */
    private function verifyOtsAnchor(string $proofBytes, string $digest, array $anchor, array $report, array &$checks): array
    {
        try {
            $proof = OtsProof::parse($proofBytes);
        } catch (RuntimeException $e) {
            $checks[] = $this->check('ancla·bloque', false, 'la prueba .ots no se puede leer: ' . $e->getMessage());
            $report['detail'] = 'prueba .ots ilegible';

            return $report;
        }

        // Las cabeceras de bloque viajan con la prueba: son lo que permite verificar sin red.
        // Si no están, el verificador dice «sin verificar» y no se inventa nada.
        $headers = [];
        foreach ($this->arrayField($anchor, 'headers') as $height => $header) {
            if (is_string($header) && $header !== '') {
                $headers[(int) $height] = $header;
            }
        }

        $verification = OtsVerifier::verify($proof, $digest, $headers);

        foreach ($verification['checks'] as $check) {
            if ($check['id'] === 'ancla·huella') {
                continue;
            }

            // «Sin verificar» no es un fallo de la prueba: es que no hay con qué comprobarla (falta
            // la cabecera). Se anota como comprobación pasada —nada se contradice— y el veredicto
            // del recibo lo degrada a «sin verificar», nunca a «verificado».
            $ok = $check['ok'] || $verification['state'] === OtsVerifier::UNVERIFIED;

            $checks[] = $this->check((string) $check['id'], $ok, (string) $check['detail']);
        }

        $report['state'] = $verification['state'];
        $report['attested_at'] = $verification['attested_at'] ?? $report['attested_at'];
        $report['detail'] = implode(' · ', array_filter(array_map(
            static fn (array $attestation): string => (string) ($attestation['detail'] ?? ''),
            $verification['attestations'],
        )));

        return $report;
    }

    /**
     * @param array<string, mixed> $report
     * @param list<array<string, mixed>> $checks
     *
     * @return array<string, mixed>
     */
    private function verifyLogAnchor(string $proofJson, string $digest, array $report, array &$checks): array
    {
        $proof = json_decode($proofJson, true);
        if (! is_array($proof) || ($proof['format'] ?? null) !== MerkleProof::FORMAT) {
            $checks[] = $this->check('ancla·inclusión', false, 'la prueba del registro no declara el formato esperado');
            $report['detail'] = 'prueba del registro ilegible';

            return $report;
        }

        $leaf = (string) ($proof['leaf'] ?? '');
        $path = is_array($proof['path'] ?? null) ? $proof['path'] : [];
        $root = (string) ($proof['root'] ?? '');
        $raw = preg_match('/^[0-9a-f]{64}$/', $leaf) === 1 ? (string) hex2bin($leaf) : '';

        $inclusionOk = $raw !== '' && $root !== '' && MerkleProof::verify($raw, $path, $root);
        $checks[] = $this->check(
            'ancla·inclusión',
            $inclusionOk,
            $inclusionOk
                ? sprintf(
                    'la huella está incluida en la raíz %s del árbol (%d de %d)',
                    $root,
                    ((int) ($proof['index'] ?? 0)) + 1,
                    (int) ($proof['size'] ?? 0),
                )
                : 'la prueba de inclusión no recalcula la raíz que declara el registro',
        );

        $sameLeaf = $digest !== '' && hash_equals($digest, $leaf);
        $checks[] = $this->check(
            'ancla·hoja',
            $sameLeaf,
            $sameLeaf ? 'la hoja del árbol es la huella del documento' : 'la hoja del árbol no es la huella del documento',
        );

        $signedAt = (string) ($proof['signed_at'] ?? '');
        // Los estados de verificación son los mismos para cualquier anclaje: confirmado, pendiente,
        // sin verificar o falla. Viven en el verificador de OpenTimestamps y se comparten.
        $report['state'] = $inclusionOk && $sameLeaf ? OtsVerifier::CONFIRMED : OtsVerifier::FAILED;
        $report['attested_at'] = $signedAt === '' ? $report['attested_at'] : $signedAt;
        $report['detail'] = 'registro ' . (string) ($proof['log'] ?? '');

        return $report;
    }
    /**
     * Lo que el recibo enseña en claro tiene que ser lo que dice el documento que se hasheó:
     * uid, tipo, origen, instante, día de trabajo, persona y centro. Es la comprobación que
     * impide que un paquete muestre una hora y comprometa otra.
     *
     * @param array<string, mixed> $record
     * @param list<array<string, mixed>> $checks
     */
    private function checkRecordBlock(array $record, string $canonical, array &$checks): void
    {
        $fields = ['kind', 'occurred_at', 'origin', 'punch_uid', 'shift_date', 'site_code', 'worker_code'];
        $declared = json_decode($canonical, true);

        if (! is_array($declared)) {
            $checks[] = $this->check('documento·bloque', false, 'el documento canónico no se puede leer');

            return;
        }

        $wrong = [];
        foreach ($fields as $field) {
            if (! array_key_exists($field, $record)) {
                $wrong[] = $field . ' (no está en el recibo)';
                continue;
            }
            $shown = $this->stringField($record, $field);
            $hashed = $this->stringField($declared, $field);
            if ($shown !== $hashed) {
                $wrong[] = sprintf('%s: el recibo dice «%s» y el documento «%s»', $field, $shown, $hashed);
            }
        }

        $checks[] = $this->check(
            'documento·bloque',
            $wrong === [],
            $wrong === [] ? 'el recibo muestra los datos del documento hasheado' : implode('; ', $wrong),
        );
    }

    /**
     * Corrección vista desde un recibo: sin fila que reconstruir se comprueba que su documento
     * sea canónico, que su hash sea el que el paquete declara y que comprometa **el hash
     * vigente de esta marca** —el eslabón que impide cambiar la marca y su corrección a la vez—.
     *
     * @param array<string, mixed> $correction
     * @param list<array<string, mixed>> $checks
     * @return array<string, mixed>
     */
    private function verifyCorrectionDocument(
        array $correction,
        string $punchUid,
        string $recordHash,
        array &$checks,
    ): array {
        $canonical = $this->stringField($correction, 'canonical');
        $declaredHash = strtolower($this->stringField($correction, 'record_sha256'));
        $supersedesHash = strtolower($this->stringField($correction, 'supersedes_hash'));

        $canonicalOk = $canonical !== '' && CanonicalJson::isCanonical($canonical);
        $checks[] = $this->check(
            'corrección·documento',
            $canonicalOk,
            $canonicalOk ? 'documento de la corrección canónico' : 'el documento de la corrección NO es canónico (o falta)',
        );

        $hashOk = $declaredHash !== '' && hash_equals($declaredHash, hash('sha256', $canonical));
        $checks[] = $this->check(
            'corrección·hash',
            $hashOk,
            $hashOk ? 'sha256:' . $declaredHash : 'el hash de la corrección NO verifica',
        );

        $linkOk = $recordHash !== '' && hash_equals($recordHash, $supersedesHash);
        $checks[] = $this->check(
            'corrección·enlace',
            $linkOk,
            $linkOk
                ? 'apunta al hash vigente de la marca correlacionada'
                : 'la corrección NO apunta al hash de la marca del recibo',
        );

        $document = json_decode($canonical, true);
        $document = is_array($document) ? $document : [];
        $targetOk = $punchUid !== ''
            && $this->stringField($correction, 'corrects_uid') === $punchUid
            && $this->stringField($document, 'supersedes_punch_uid') === $punchUid
            && strtolower($this->stringField($document, 'supersedes_hash')) === $supersedesHash;
        $checks[] = $this->check(
            'corrección·marca',
            $targetOk,
            $targetOk ? 'la corrección corrige esta marca con este hash' : 'la corrección no señala a esta marca con este hash',
        );

        return [
            'uid' => $this->stringField($correction, 'uid'),
            'author' => $this->stringField($correction, 'author'),
            'reason' => $this->stringField($correction, 'reason'),
            'replaces_uid' => $this->stringField($correction, 'replaces_uid'),
            'corrects_hash' => $supersedesHash,
            'record_hash' => $declaredHash,
        ];
    }

    /**
     * Traduce un sello o un refrendo del paquete a la forma que usan las comprobaciones
     * (la misma que devuelven las consultas de `seal` y `seal_refresh`).
     *
     * @param array<string, mixed> $stamp
     * @return array<string, mixed>
     */
    private function stampFields(array $stamp): array
    {
        $genTime = $this->stringField($stamp, 'gen_time');

        return [
            'uid' => $this->stringField($stamp, 'uid'),
            'policy_oid' => $this->stringField($stamp, 'policy_oid'),
            'serial_number' => $this->stringField($stamp, 'serial_number'),
            'gen_time' => $genTime,
            'gen_time_canon' => $genTime,
            'message_imprint_hex' => $this->stringField($stamp, 'message_imprint'),
            'token_sha256_hex' => $this->stringField($stamp, 'token_sha256'),
            'token_b64' => $this->stringField($stamp, 'token'),
        ];
    }

    /** @param array<string, mixed> $row */
    private function stringField(array $row, string $key): string
    {
        $value = $row[$key] ?? null;

        return is_string($value) ? $value : (is_int($value) ? (string) $value : '');
    }

    /** @param array<string, mixed> $row @return array<mixed> */
    private function arrayField(array $row, string $key): array
    {
        $value = $row[$key] ?? null;

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, string> $row
     * @param list<string> $failures
     * @return array<string, mixed>
     */
    private function verifyPunch(array $row, array &$failures): array
    {
        $uid = $row['uid'];
        $storedCanonical = $row['canonical'];
        $storedHash = $row['record_hash'];
        $checks = [];

        $canonicalIsCanonical = CanonicalJson::isCanonical($storedCanonical);
        $checks[] = $this->check(
            'canonical',
            $canonicalIsCanonical,
            $canonicalIsCanonical ? 'documento canónico bien formado' : 'el documento guardado NO es canónico',
        );

        $record = new PunchRecord(
            $uid,
            $row['worker_code'],
            $row['site_code'],
            $row['shift_date'],
            $row['kind'],
            Instant::fromCanonical($row['occurred_at_canon']),
            $row['origin'],
            $row['supersedes_uid'] === null || $row['supersedes_uid'] === '' ? null : $row['supersedes_uid'],
        );
        $recomputed = $this->canonicalizer->punch($record);
        $checks[] = $this->check(
            'documento',
            hash_equals($storedCanonical, $recomputed),
            hash_equals($storedCanonical, $recomputed)
                ? 'las columnas reconstruyen el mismo documento'
                : 'el documento guardado NO se reconstruye desde las columnas',
        );

        $recomputedHash = hash('sha256', $recomputed);
        $checks[] = $this->check(
            'hash',
            hash_equals($storedHash, $recomputedHash),
            hash_equals($storedHash, $recomputedHash)
                ? 'sha256:' . $storedHash
                : sprintf('el hash guardado es %s y el recalculado %s', $storedHash, $recomputedHash),
        );

        $seal = $this->fetchRow(
            'SELECT uid, punch_uid, policy_oid, serial_number, gen_time, tsa_subject, level,
                    to_char(gen_time AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS gen_time_canon,
                    encode(message_imprint, \'hex\') AS message_imprint_hex,
                    encode(token_sha256, \'hex\') AS token_sha256_hex,
                    encode(token, \'base64\') AS token_b64,
                    provider_code, ca_chain_pem,
                    encode(ca_chain_sha256, \'hex\') AS ca_chain_sha256_hex
               FROM seal WHERE punch_uid = :uid',
            [':uid' => $uid],
        );
        $sealReport = null;
        if ($seal !== null) {
            $sealReport = $this->verifySeal($seal, $storedHash, $checks);
        }

        $refreshes = [];
        if ($seal !== null) {
            // El token anterior es el del propio sello, que ya está en la fila: el refrendo
            // (A.4.2.f) sella ese token, no la marca.
            $previousTokenSha = (string) $seal['token_sha256_hex'];
            foreach ($this->fetchAll(
                'SELECT uid, seal_uid, policy_oid, serial_number, gen_time,
                        to_char(gen_time AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS gen_time_canon,
                        encode(message_imprint, \'hex\') AS message_imprint_hex,
                        encode(token_sha256, \'hex\') AS token_sha256_hex,
                        encode(token, \'base64\') AS token_b64
                   FROM seal_refresh WHERE seal_uid = :uid ORDER BY gen_time, uid',
                [':uid' => $seal['uid']],
            ) as $refresh) {
                $refreshes[] = $this->verifyRefresh($refresh, $previousTokenSha, $checks);
            }
        }

        $correction = $this->fetchRow(
            'SELECT uid, corrects_uid, replaces_uid, author, reason, corrected_at, canonical,
                    encode(corrects_hash, \'hex\') AS corrects_hash_hex,
                    encode(record_hash, \'hex\') AS record_hash_hex
               FROM punch_correction WHERE corrects_uid = :uid',
            [':uid' => $uid],
        );
        $correctionReport = null;
        if ($correction !== null) {
            $correctionReport = $this->verifyCorrection($correction, $storedHash, $checks);
        }

        foreach ($checks as $check) {
            if ($check['ok'] !== true) {
                $failures[] = sprintf('%s: %s (%s)', $uid, $check['name'], $check['detail']);
            }
        }

        return [
            'uid' => $uid,
            'kind' => $row['kind'],
            'origin' => $row['origin'],
            'occurred_at' => $row['occurred_at_canon'],
            'worker_code' => $row['worker_code'],
            'site_code' => $row['site_code'],
            'record_hash' => $storedHash,
            'supersedes_uid' => $row['supersedes_uid'],
            'checks' => $checks,
            'seal' => $sealReport,
            'seal_refreshes' => $refreshes,
            'correction' => $correctionReport,
            'ok' => ! in_array(false, array_column($checks, 'ok'), true),
        ];
    }

    /**
     * @param array<string, mixed> $seal
     * @param list<array<string, mixed>> $checks
     * @return array<string, mixed>
     */
    private function verifySeal(array $seal, string $punchHash, array &$checks): array
    {
        $imprint = (string) $seal['message_imprint_hex'];
        $token = $this->decodeToken((string) $seal['token_b64']);
        $tokenSha = (string) $seal['token_sha256_hex'];

        $checks[] = $this->check(
            'sello·huella',
            hash_equals($punchHash, $imprint),
            hash_equals($punchHash, $imprint)
                ? 'message_imprint = hash de la marca'
                : sprintf('el sello guarda %s y la marca es %s', $imprint, $punchHash),
        );

        $tokenShaOk = hash_equals($tokenSha, hash('sha256', $token));
        $checks[] = $this->check(
            'sello·token',
            $tokenShaOk,
            $tokenShaOk ? 'token sha256:' . $tokenSha : 'el token guardado NO corresponde a su sha256',
        );

        $tstInfo = $this->tstInfoOf($token, 'sello', $checks);
        if ($tstInfo !== null) {
            $this->checkStampMetadata('sello', $tstInfo, $seal, $checks);
        }

        // La cadena con la que se verifica es la DEL SELLO, no la de la configuración de hoy.
        // Es lo que permite cambiar de PSC sin romper la evidencia anterior: un token emitido
        // por A se comprueba con la cadena de A aunque la instancia ya selle con B.
        $rawChain = (string) ($seal['ca_chain_pem'] ?? '');
        $verifier = $this->timestampAuthority;

        if (trim($rawChain) !== '') {
            $declared = (string) ($seal['ca_chain_sha256_hex'] ?? '');
            // Se compara byte a byte lo guardado: el hash se calculó sobre el PEM tal cual
            // llegó del proveedor, saltos de línea incluidos.
            $chainIsIntact = hash_equals($declared, hash('sha256', $rawChain));
            $checks[] = $this->check(
                'sello·cadena',
                $chainIsIntact,
                $chainIsIntact
                    ? 'la cadena guardada con el sello es la que se registró (sha256:' . $declared . ')'
                    : 'la cadena guardada con el sello NO corresponde a su sha256',
            );

            $verifier = new OpensslTimestamp(caPem: $rawChain);
        }

        $openssl = $verifier?->verify($token, $imprint)
            ?? ['status' => 'skipped', 'detail' => 'verificación externa no configurada'];

        $checks[] = $this->check(
            'sello·enlace',
            $openssl['status'] !== 'failed',
            sprintf('openssl ts -verify -digest: %s (%s)', $openssl['status'], $openssl['detail']),
        );

        return [
            'uid' => $seal['uid'],
            'provider_code' => $seal['provider_code'] ?? null,
            'policy_oid' => $seal['policy_oid'],
            'serial_number' => $seal['serial_number'],
            'gen_time' => $seal['gen_time'],
            // El nivel se lee de la fila (o del documento, en un recibo descargado): es lo
            // que permite decir «sello propio» sin volver a preguntar cómo está configurada
            // la instalación hoy.
            'level' => isset($seal['level']) && is_string($seal['level']) ? $seal['level'] : null,
            'level_note' => isset($seal['level']) && is_string($seal['level']) ? SealLevel::note($seal['level']) : '',
            'message_imprint' => $imprint,
            'token_sha256' => $tokenSha,
            'ca_chain_sha256' => $seal['ca_chain_sha256_hex'] ?? null,
            'openssl' => $openssl['status'],
            'openssl_detail' => $openssl['detail'],
        ];
    }

    /**
     * @param array<string, mixed> $refresh
     * @param string $previousTokenSha SHA-256 (hex) del token que el refrendo tiene que sellar
     * @param list<array<string, mixed>> $checks
     * @return array<string, mixed>
     */
    private function verifyRefresh(array $refresh, string $previousTokenSha, array &$checks): array
    {
        $imprint = (string) $refresh['message_imprint_hex'];

        $checks[] = $this->check(
            'refrendo·huella',
            hash_equals($previousTokenSha, $imprint),
            hash_equals($previousTokenSha, $imprint)
                ? 'el refrendo sella el token anterior'
                : 'el refrendo NO sella el token anterior',
        );

        $token = $this->decodeToken((string) $refresh['token_b64']);
        $tokenShaOk = hash_equals((string) $refresh['token_sha256_hex'], hash('sha256', $token));
        $checks[] = $this->check(
            'refrendo·token',
            $tokenShaOk,
            $tokenShaOk ? 'token del refrendo íntegro' : 'el token del refrendo NO corresponde a su sha256',
        );

        $tstInfo = $this->tstInfoOf($token, 'refrendo', $checks);
        if ($tstInfo !== null) {
            $this->checkStampMetadata('refrendo', $tstInfo, $refresh, $checks);
        }

        $openssl = $this->timestampAuthority?->verify($token, $imprint)
            ?? ['status' => 'skipped', 'detail' => 'verificación externa no configurada'];
        $checks[] = $this->check(
            'refrendo·enlace',
            $openssl['status'] !== 'failed',
            sprintf('openssl ts -verify -digest: %s (%s)', $openssl['status'], $openssl['detail']),
        );

        return [
            'uid' => $refresh['uid'],
            'gen_time' => $refresh['gen_time'],
            'message_imprint' => $imprint,
            'openssl' => $openssl['status'],
        ];
    }

    /**
     * @param array<string, mixed> $correction
     * @param list<array<string, mixed>> $checks
     * @return array<string, mixed>
     */
    private function verifyCorrection(array $correction, string $correctedHash, array &$checks): array
    {
        $storedCanonical = (string) $correction['canonical'];
        $correctionRecord = new CorrectionRecord(
            (string) $correction['uid'],
            (string) $correction['corrects_uid'],
            (string) $correction['replaces_uid'],
            (string) $correction['corrects_hash_hex'],
            (string) $correction['author'],
            (string) $correction['reason'],
            Instant::fromPg((string) $correction['corrected_at']),
        );
        $recomputed = $this->canonicalizer->correction($correctionRecord);
        $documentOk = hash_equals($storedCanonical, $recomputed);
        $checks[] = $this->check(
            'corrección·documento',
            $documentOk,
            $documentOk
                ? 'documento de la corrección reconstruible'
                : 'el documento de la corrección NO se reconstruye desde las columnas',
        );

        $hashOk = hash_equals((string) $correction['record_hash_hex'], hash('sha256', $recomputed));
        $checks[] = $this->check(
            'corrección·hash',
            $hashOk,
            $hashOk ? 'sha256:' . $correction['record_hash_hex'] : 'el hash de la corrección NO verifica',
        );

        $linkOk = hash_equals($correctedHash, (string) $correction['corrects_hash_hex']);
        $checks[] = $this->check(
            'corrección·enlace',
            $linkOk,
            $linkOk
                ? 'apunta al hash vigente de la marca corregida'
                : 'la corrección NO apunta al hash de la marca corregida',
        );

        return [
            'uid' => $correction['uid'],
            'author' => $correction['author'],
            'reason' => $correction['reason'],
            'replaces_uid' => $correction['replaces_uid'],
            'corrects_hash' => $correction['corrects_hash_hex'],
            'record_hash' => $correction['record_hash_hex'],
        ];
    }

    /**
     * TSTInfo del token, o un fallo explícito si el token no se deja leer: un token cuyos
     * metadatos no se pueden extraer no confirma las columnas.
     *
     * @param list<array<string, mixed>> $checks
     */
    private function tstInfoOf(string $token, string $prefix, array &$checks): ?TstInfo
    {
        try {
            $tstInfo = TstInfo::fromTimestampToken($token);
        } catch (TimestampException $e) {
            $checks[] = $this->check(
                $prefix . '·tstinfo',
                false,
                'el token no expone un TSTInfo legible: ' . $e->getMessage(),
            );

            return null;
        }

        $checks[] = $this->check($prefix . '·tstinfo', true, 'metadatos leídos del propio token');

        return $tstInfo;
    }

    /**
     * Compara los metadatos guardados en columnas con los que dice el token.
     *
     * La firma del PSC cubre el token, no estas columnas: son una copia que el documento de
     * evidencia muestra (A.4.2) y que hasta ahora nadie revalidaba. Si se retoca una columna,
     * la firma sigue siendo válida y la fila miente; aquí se nombra el campo que no cuadra.
     *
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $checks
     */
    private function checkStampMetadata(string $prefix, TstInfo $tstInfo, array $row, array &$checks): void
    {
        $storedPolicy = (string) $row['policy_oid'];
        $derivedPolicy = $tstInfo->policy();
        $checks[] = $this->check(
            $prefix . '·política',
            hash_equals($storedPolicy, $derivedPolicy),
            $storedPolicy === $derivedPolicy
                ? 'policy_oid ' . $derivedPolicy . ' = la del token'
                : sprintf('la columna policy_oid dice %s y el token dice %s', $storedPolicy, $derivedPolicy),
        );

        $storedSerial = (string) $row['serial_number'];
        $derivedSerial = $tstInfo->serialNumber();
        $checks[] = $this->check(
            $prefix . '·serial',
            hash_equals($storedSerial, $derivedSerial),
            $storedSerial === $derivedSerial
                ? 'serial_number ' . $derivedSerial . ' = el del token'
                : sprintf('la columna serial_number dice %s y el token dice %s', $storedSerial, $derivedSerial),
        );

        $storedGenTime = (string) $row['gen_time_canon'];
        $derivedGenTime = Instant::toCanonical($tstInfo->genTime());
        $checks[] = $this->check(
            $prefix . '·genTime',
            hash_equals($storedGenTime, $derivedGenTime),
            $storedGenTime === $derivedGenTime
                ? 'gen_time ' . $derivedGenTime . ' = el del token'
                : sprintf('la columna gen_time dice %s y el token dice %s', $storedGenTime, $derivedGenTime),
        );
    }

    /** @return array{name: string, ok: bool, detail: string} */
    private function check(string $name, bool $ok, string $detail): array
    {
        return ['name' => $name, 'ok' => $ok, 'detail' => $detail];
    }

    /**
     * El token se lee como texto base64 desde la base (PostgreSQL inserta saltos de
     * línea cada 76 caracteres al codificar); aquí vuelve a ser DER.
     */
    private function decodeToken(string $base64): string
    {
        $decoded = base64_decode((string) preg_replace('/\s+/', '', $base64), true);
        if ($decoded === false) {
            throw new RuntimeException('El token guardado no es base64 válido');
        }

        return $decoded;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return array<string, mixed>|null
     */
    private function fetchRow(string $sql, array $parameters): ?array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);
        $row = $statement->fetch();

        return $row === false ? null : $row;
    }

    /**
     * @param array<string, mixed> $parameters
     * @return list<array<string, mixed>>
     */
    private function fetchAll(string $sql, array $parameters): array
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return $statement->fetchAll();
    }
}
