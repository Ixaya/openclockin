<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Anchor;

use PDO;
use PDOException;

/**
 * Las pruebas de anclaje, en la base: guardarlas, saber cuáles faltan y leer las que van al
 * recibo.
 *
 * Tres cosas que este objeto hace y que son fáciles de hacer mal a mano:
 *
 *  1. **Guardar es idempotente.** La huella ya viajó al calendario antes de escribir la fila: si
 *     el proceso muere entre una cosa y la otra, el reintento vuelve a pedirla (no hace daño) y
 *     choca con `anchor_one_per_provider`. Ese choque no es un fallo: se trata como «ya está».
 *  2. **Mejorar no borra.** Cuando una prueba pendiente pasa a confirmada se inserta una fila
 *     nueva que apunta a la anterior (`upgrades_uid`). La pendiente se queda: forma parte del
 *     expediente y su fecha dice cuándo se pidió el anclaje.
 *  3. **Lo que se lee es la última de cada proveedor.** El recibo enseña una prueba por tercero
 *     —la mejor que hay— y no la cadena entera, que es historia y no evidencia.
 */
final class AnchorStore
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * Guarda una prueba. Devuelve su uid, o `null` si esa marca ya tenía prueba de ese proveedor
     * (el caso del reintento, que no es un error).
     */
    public function record(string $punchUid, AnchorProof $proof, ?string $upgradesUid = null): ?string
    {
        $headers = [];
        foreach ($proof->headers as $height => $header) {
            $headers[] = ['height' => (int) $height, 'header' => $header];
        }

        $statement = $this->pdo->prepare(
            'INSERT INTO anchor
                 (punch_uid, provider_code, kind, level, digest, proof, proof_sha256, state,
                  attested_at, headers, detail, upgrades_uid)
             VALUES
                 (:punch, :provider, :kind, :level, decode(:digest, \'hex\'), decode(:proof, \'hex\'),
                  decode(:proof_sha, \'hex\'), :state, CAST(:attested AS timestamptz),
                  CAST(:headers AS jsonb), :detail, :upgrades)
             RETURNING uid'
        );

        try {
            $statement->execute([
                ':punch' => $punchUid,
                ':provider' => $proof->providerCode,
                ':kind' => $proof->kind,
                ':level' => $proof->level,
                ':digest' => $proof->digestHex,
                ':proof' => bin2hex($proof->proofBytes),
                ':proof_sha' => $proof->proofSha256(),
                ':state' => $proof->state,
                ':attested' => $proof->attestedAt,
                ':headers' => json_encode($headers, JSON_UNESCAPED_SLASHES),
                ':detail' => $proof->detail === '' ? null : $proof->detail,
                ':upgrades' => $upgradesUid,
            ]);
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') {
                return null;
            }
            throw $e;
        }

        $uid = $statement->fetchColumn();

        return $uid === false ? null : (string) $uid;
    }

    /** ¿Esta marca ya tiene prueba de este proveedor? Es lo que consulta el worker antes de pedir. */
    public function has(string $punchUid, string $providerCode): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM anchor WHERE punch_uid = :punch AND provider_code = :provider LIMIT 1'
        );
        $statement->execute([':punch' => $punchUid, ':provider' => $providerCode]);

        return $statement->fetchColumn() !== false;
    }

    /**
     * Las pruebas vigentes de una marca: la última de cada proveedor (la que nadie ha mejorado).
     * Es lo que va al recibo.
     *
     * @return list<array<string, mixed>>
     */
    public function latestForPunch(string $punchUid): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.uid, a.provider_code, a.kind, a.level, a.state, a.detail,
                    encode(a.digest, \'hex\') AS digest,
                    encode(a.proof, \'base64\') AS proof_b64,
                    encode(a.proof_sha256, \'hex\') AS proof_sha256,
                    a.headers,
                    to_char(a.attested_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS attested_at,
                    to_char(a.anchored_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS anchored_at
               FROM anchor a
              WHERE a.punch_uid = :punch
                AND NOT EXISTS (SELECT 1 FROM anchor child WHERE child.upgrades_uid = a.uid)
              ORDER BY a.provider_code'
        );
        $statement->execute([':punch' => $punchUid]);

        return array_map([self::class, 'normalise'], $statement->fetchAll());
    }

    /**
     * Las pruebas pendientes que se pueden mejorar, de un proveedor. Es lo que recorre
     * `bin/anchor-upgrade`.
     *
     * @return list<array{uid: string, punch_uid: string, proof: string, provider_code: string}>
     */
    public function pendingOf(string $providerCode, int $limit): array
    {
        $statement = $this->pdo->prepare(
            'SELECT a.uid, a.punch_uid, a.provider_code, encode(a.proof, \'base64\') AS proof_b64
               FROM anchor a
              WHERE a.provider_code = :provider
                AND a.state = \'pending\'
                AND NOT EXISTS (SELECT 1 FROM anchor child WHERE child.upgrades_uid = a.uid)
              ORDER BY a.anchored_at
              LIMIT :limite'
        );
        $statement->bindValue(':provider', $providerCode);
        $statement->bindValue(':limite', $limit, PDO::PARAM_INT);
        $statement->execute();

        return array_map(
            static fn (array $row): array => [
                'uid' => (string) $row['uid'],
                'punch_uid' => (string) $row['punch_uid'],
                'provider_code' => (string) $row['provider_code'],
                'proof' => base64_decode((string) $row['proof_b64'], true) ?: '',
            ],
            $statement->fetchAll(),
        );
    }

    /**
     * Lo que publica `/salud` y lo que se mira cuando algo no cuadra: cuántas pruebas hay, cuántas
     * esperan bloque y cuántas están confirmadas.
     *
     * @return array{pending: int, confirmed: int, punches: int}
     */
    public function summary(): array
    {
        $row = $this->pdo->query(
            'SELECT count(*) FILTER (WHERE state = \'pending\') AS pending,
                    count(*) FILTER (WHERE state = \'confirmed\') AS confirmed,
                    count(DISTINCT punch_uid) AS punches
               FROM anchor'
        )->fetch();

        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'confirmed' => (int) ($row['confirmed'] ?? 0),
            'punches' => (int) ($row['punches'] ?? 0),
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function normalise(array $row): array
    {
        $headers = [];
        if (isset($row['headers']) && is_string($row['headers']) && $row['headers'] !== '') {
            /** @var array<int, array{height: int, header: string}>|null $decoded */
            $decoded = json_decode($row['headers'], true);
            foreach (is_array($decoded) ? $decoded : [] as $entry) {
                if (is_array($entry) && isset($entry['height'], $entry['header'])) {
                    $headers[(int) $entry['height']] = (string) $entry['header'];
                }
            }
        }

        $row['headers'] = $headers;
        $row['proof'] = base64_decode((string) $row['proof_b64'], true) ?: '';

        return $row;
    }
}
