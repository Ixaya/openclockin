<?php

declare(strict_types=1);

namespace OpenClockIn;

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
 */
final class ChainVerifier
{
    public function __construct(
        private readonly PDO $pdo,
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
        $statement = $this->pdo->query(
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

        $seals = (int) $this->pdo->query('SELECT count(*) FROM seal')->fetchColumn();
        $refreshes = (int) $this->pdo->query('SELECT count(*) FROM seal_refresh')->fetchColumn();
        $corrections = (int) $this->pdo->query('SELECT count(*) FROM punch_correction')->fetchColumn();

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
            'SELECT uid, punch_uid, policy_oid, serial_number, gen_time, tsa_subject,
                    to_char(gen_time AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS gen_time_canon,
                    encode(message_imprint, \'hex\') AS message_imprint_hex,
                    encode(token_sha256, \'hex\') AS token_sha256_hex,
                    encode(token, \'base64\') AS token_b64
               FROM seal WHERE punch_uid = :uid',
            [':uid' => $uid],
        );
        $sealReport = null;
        if ($seal !== null) {
            $sealReport = $this->verifySeal($seal, $storedHash, $checks);
        }

        $refreshes = [];
        if ($seal !== null) {
            foreach ($this->fetchAll(
                'SELECT uid, seal_uid, policy_oid, serial_number, gen_time,
                        to_char(gen_time AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS gen_time_canon,
                        encode(message_imprint, \'hex\') AS message_imprint_hex,
                        encode(token_sha256, \'hex\') AS token_sha256_hex,
                        encode(token, \'base64\') AS token_b64
                   FROM seal_refresh WHERE seal_uid = :uid ORDER BY gen_time, uid',
                [':uid' => $seal['uid']],
            ) as $refresh) {
                $refreshes[] = $this->verifyRefresh($refresh, (string) $seal['uid'], $checks);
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

        $openssl = $this->timestampAuthority?->verify($token, $imprint)
            ?? ['status' => 'skipped', 'detail' => 'verificación externa no configurada'];

        $checks[] = $this->check(
            'sello·enlace',
            $openssl['status'] !== 'failed',
            sprintf('openssl ts -verify -digest: %s (%s)', $openssl['status'], $openssl['detail']),
        );

        return [
            'uid' => $seal['uid'],
            'policy_oid' => $seal['policy_oid'],
            'serial_number' => $seal['serial_number'],
            'gen_time' => $seal['gen_time'],
            'message_imprint' => $imprint,
            'token_sha256' => $tokenSha,
            'openssl' => $openssl['status'],
            'openssl_detail' => $openssl['detail'],
        ];
    }

    /**
     * @param array<string, mixed> $refresh
     * @param list<array<string, mixed>> $checks
     * @return array<string, mixed>
     */
    private function verifyRefresh(array $refresh, string $parentSealUid, array &$checks): array
    {
        $imprint = (string) $refresh['message_imprint_hex'];
        $seal = $this->fetchRow(
            'SELECT encode(token_sha256, \'hex\') AS token_sha256_hex FROM seal WHERE uid = :uid',
            [':uid' => $parentSealUid],
        );
        $previousTokenSha = $seal === null ? '' : (string) $seal['token_sha256_hex'];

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
