<?php

declare(strict_types=1);

/*
 * This file is part of OpenClockIn.
 * Copyright (C) 2026 Ixaya.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OpenClockIn\Seal;

use OpenClockIn\OpensslTimestamp;
use PDO;

/**
 * El registro de proveedores de sellado (tabla `sealing_provider`).
 *
 * Es la respuesta a «¿quién firma mis constancias?». Doce prestadores acreditados hablan el
 * mismo RFC 3161, así que lo que cambia entre ellos es dato: endpoint, política, cadena de
 * certificados y forma de autenticarse. Ningún proveedor se da de alta en el código, y no se
 * puede sellar con una URL que no esté registrada con nombre, razón social y fecha de
 * acreditación.
 *
 * Tres reglas que este objeto hace cumplir, y por qué:
 *
 *  1. **Una instancia, un proveedor activo.** El índice parcial
 *     `sealing_provider_one_active` lo impone en la base; aquí se cambia en una transacción
 *     (desactivar el anterior y activar el nuevo) para que no haya un momento con dos.
 *  2. **Producción no se activa sin conformidad.** Un proveedor sólo sella marcas reales
 *     después de que `bin/psc-conformance` haya sellado un registro sintético contra su
 *     entorno de pruebas y `openssl ts -verify` lo haya aceptado con su cadena. La prueba se
 *     registra en la fila; el trigger es el que impide saltárselo con un UPDATE a mano.
 *  3. **Ninguna credencial en la base.** `auth_secret_ref` es el NOMBRE de la variable de
 *     entorno que trae el secreto. Aquí se lee al sellar y no se guarda nunca.
 *
 * El transporte sigue siendo `HttpTransport` para todos: por HTTP se manda la petición
 * RFC 3161 y se recibe la respuesta. Un PSC «distinto» no necesita código distinto.
 */
final class ProviderRegistry
{
    public const AUTH_NONE = 'none';
    public const AUTH_BASIC = 'basic';
    public const AUTH_MTLS = 'mtls';
    public const AUTH_IP_ALLOWLIST = 'ip_allowlist';

    public const ENVIRONMENT_TEST = 'test';
    public const ENVIRONMENT_PRODUCTION = 'production';

    private const CODE_SHAPE = '/^[a-z0-9][a-z0-9-]{1,63}$/';
    private const SECRET_REF_SHAPE = '/^[A-Z][A-Z0-9_]{2,63}$/';
    private const ENDPOINT_SHAPE = '#^https?://[^\s]+$#';
    private const POLICY_OID_SHAPE = '/^[0-9]+(\.[0-9]+)+$/';

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $appEnv = 'development',
    ) {
    }

    public static function fromEnvironment(PDO $pdo): self
    {
        $appEnv = getenv('APP_ENV');

        return new self($pdo, $appEnv === false || trim($appEnv) === '' ? 'development' : trim($appEnv));
    }

    /**
     * Todos los proveedores registrados, con el activo primero y luego por prestador y
     * entorno: es la lista que se le enseña al administrador para elegir.
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        $statement = $this->pdo->query(
            'SELECT uid, code, psc_code, name, legal_name,
                    to_char(dof_accredited_on, \'YYYY-MM-DD\') AS dof_accredited_on,
                    environment, endpoint, policy_oid, auth_kind, auth_secret_ref,
                    timeout_seconds, active,
                    ca_chain_pem IS NOT NULL AS has_ca_chain,
                    to_char(conformance_tested_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS conformance_tested_at,
                    conformance_ok, conformance_detail
               FROM sealing_provider
              ORDER BY active DESC, psc_code, environment'
        );

        return array_map([self::class, 'normaliseRow'], $statement->fetchAll());
    }

    /** @return array<string, mixed>|null */
    public function row(string $code): ?array
    {
        $statement = $this->pdo->prepare(
            'SELECT uid, code, psc_code, name, legal_name,
                    to_char(dof_accredited_on, \'YYYY-MM-DD\') AS dof_accredited_on,
                    environment, endpoint, policy_oid, ca_chain_pem, auth_kind, auth_secret_ref,
                    timeout_seconds, active,
                    ca_chain_pem IS NOT NULL AS has_ca_chain,
                    to_char(conformance_tested_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS conformance_tested_at,
                    conformance_ok, conformance_detail
               FROM sealing_provider WHERE code = :code'
        );
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        return $row === false ? null : self::normaliseRow($row);
    }

    /** @return array<string, mixed>|null */
    public function activeRow(): ?array
    {
        $statement = $this->pdo->query(
            'SELECT uid, code, psc_code, name, legal_name,
                    to_char(dof_accredited_on, \'YYYY-MM-DD\') AS dof_accredited_on,
                    environment, endpoint, policy_oid, ca_chain_pem, auth_kind, auth_secret_ref,
                    timeout_seconds, active,
                    ca_chain_pem IS NOT NULL AS has_ca_chain,
                    to_char(conformance_tested_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS"Z"\') AS conformance_tested_at,
                    conformance_ok, conformance_detail
               FROM sealing_provider WHERE active'
        );
        $row = $statement->fetch();

        return $row === false ? null : self::normaliseRow($row);
    }

    /**
     * El proveedor con el que esta instalación sella, o `null` si no hay ninguno registrado
     * todavía (una instalación que viene de la v1 y sigue con `OPENCLOCKIN_PSC_URL`).
     *
     * @throws TransportRefused si hay uno activo pero no se puede usar
     */
    public function activeOrNull(): ?SealingProvider
    {
        $row = $this->activeRow();

        return $row === null ? null : $this->provider($row);
    }

    /** @throws TransportRefused */
    public function active(): SealingProvider
    {
        $provider = $this->activeOrNull();
        if ($provider === null) {
            throw new TransportRefused(
                'no hay ningún proveedor de sellado activo: regístrelo con bin/seal-provider y actívelo '
                . '(bin/seal-provider --activate=<code>), o configure OPENCLOCKIN_PSC_URL'
            );
        }

        return $provider;
    }

    /**
     * Construye el proveedor de una fila. Es la costura que usa también la prueba de
     * conformidad, para que lo que se prueba sea exactamente lo que después sella marcas.
     *
     * `$allowTestInProduction` es la única excepción, y sólo la usa `bin/psc-conformance`:
     * probar el entorno de PRUEBAS de un prestador desde una instalación de producción es
     * justo lo que hay que poder hacer antes de activar su producción. Lo que sella en ese
     * caso es un registro sintético, nunca una marca.
     *
     * @param array<string, mixed> $row
     *
     * @throws TransportRefused
     */
    public function provider(array $row, bool $allowTestInProduction = false): SealingProvider
    {
        $code = (string) $row['code'];
        $environment = (string) $row['environment'];

        if (! $allowTestInProduction && $this->isProduction() && $environment === self::ENVIRONMENT_TEST) {
            throw new TransportRefused(sprintf(
                'el proveedor "%s" es de pruebas (endpoint %s): con APP_ENV=production no se puede sellar '
                . 'con él. Su token lo firma un certificado que nadie acredita y guardarlo como constancia '
                . 'sería mentir en la base; active el entorno de producción del mismo prestador.',
                $code,
                (string) $row['endpoint'],
            ));
        }

        $auth = $this->authOf($row);
        $chain = self::stringOrNull($row['ca_chain_pem'] ?? null);

        return new SealClient(
            new HttpTransport(
                (string) $row['endpoint'],
                (int) $row['timeout_seconds'],
                null,
                $auth['authorization'],
                $auth['ssl'],
            ),
            self::stringOrNull($row['policy_oid'] ?? null),
            new OpensslTimestamp(caPem: $chain),
            $code,
            $chain,
        );
    }

    /**
     * Da de alta un proveedor. Nunca queda activo: activar es una decisión aparte y con
     * reglas (`activate()`).
     *
     * @param array<string, mixed> $fields
     *
     * @return string el código con el que quedó registrado
     *
     * @throws ProviderRefused
     */
    public function register(array $fields): string
    {
        $row = $this->validated($fields);

        $statement = $this->pdo->prepare(
            'INSERT INTO sealing_provider
                 (code, psc_code, name, legal_name, dof_accredited_on, environment, endpoint,
                  policy_oid, ca_chain_pem, ca_chain_sha256, auth_kind, auth_secret_ref, timeout_seconds)
             VALUES
                 (:code, :psc_code, :name, :legal_name, :dof, :environment, :endpoint,
                  :policy_oid, :ca_chain_pem, decode(:ca_chain_sha256, \'hex\'), :auth_kind, :auth_secret_ref, :timeout)'
        );

        try {
            $statement->execute([
                ':code' => $row['code'],
                ':psc_code' => $row['psc_code'],
                ':name' => $row['name'],
                ':legal_name' => $row['legal_name'],
                ':dof' => $row['dof_accredited_on'],
                ':environment' => $row['environment'],
                ':endpoint' => $row['endpoint'],
                ':policy_oid' => $row['policy_oid'],
                ':ca_chain_pem' => $row['ca_chain_pem'],
                ':ca_chain_sha256' => $row['ca_chain_pem'] === null ? null : hash('sha256', $row['ca_chain_pem']),
                ':auth_kind' => $row['auth_kind'],
                ':auth_secret_ref' => $row['auth_secret_ref'],
                ':timeout' => $row['timeout_seconds'],
            ]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new ProviderRefused(sprintf(
                    'ya hay un proveedor "%s" o un entorno %s del prestador "%s" registrado',
                    $row['code'],
                    $row['environment'],
                    $row['psc_code'],
                ));
            }
            throw $e;
        }

        return $row['code'];
    }

    /**
     * Activa un proveedor y desactiva el que hubiera. Es el único camino: nunca se escribe
     * `active` a mano en el producto.
     *
     * @throws ProviderRefused
     */
    public function activate(string $code): void
    {
        $row = $this->row($code);
        if ($row === null) {
            throw new ProviderRefused('no hay ningún proveedor registrado con el código "' . $code . '"');
        }

        if ((string) $row['environment'] === self::ENVIRONMENT_PRODUCTION) {
            // El trigger lo impone igual; aquí se explica ANTES de tocar nada y con el remedio.
            if (! $this->hasConformance((string) $row['psc_code'])) {
                throw new ProviderRefused(sprintf(
                    'no se puede activar en producción "%s": no hay prueba de conformidad aprobada de "%s". '
                    . 'Ejecute bin/psc-conformance --provider=<su entorno de pruebas> y vuelva a intentarlo.',
                    $code,
                    (string) $row['psc_code'],
                ));
            }

            if (! str_starts_with((string) $row['endpoint'], 'https://')) {
                throw new ProviderRefused(sprintf(
                    'no se puede activar en producción "%s": su endpoint no es https y la huella de las '
                    . 'marcas no puede viajar en claro',
                    $code,
                ));
            }
        }

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE sealing_provider SET active = false, updated_at = now() WHERE active AND code <> :code'
            )->execute([':code' => $code]);

            $this->pdo->prepare(
                'UPDATE sealing_provider SET active = true, updated_at = now() WHERE code = :code'
            )->execute([':code' => $code]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Guarda el resultado de una prueba de conformidad (lo que hace `bin/psc-conformance`).
     * Guardar un fallo es tan importante como guardar un acierto: deja la fecha y el motivo.
     */
    public function recordConformance(string $code, bool $ok, string $detail): void
    {
        $statement = $this->pdo->prepare(
            'UPDATE sealing_provider
                SET conformance_tested_at = now(),
                    conformance_ok = :ok,
                    conformance_detail = :detail,
                    updated_at = now()
              WHERE code = :code'
        );
        $statement->bindValue(':ok', $ok, \PDO::PARAM_BOOL);
        $statement->bindValue(':detail', $detail === '' ? null : $detail);
        $statement->bindValue(':code', $code);
        $statement->execute();

        if ($statement->rowCount() === 0) {
            throw new ProviderRefused('no hay ningún proveedor registrado con el código "' . $code . '"');
        }
    }

    /**
     * ¿Hay una prueba de conformidad aprobada de este prestador, en cualquiera de sus
     * entornos? Es la que habilita su producción: un sello sintético contra producción no
     * se hace nunca, así que la prueba se corre contra el entorno de pruebas.
     */
    public function hasConformance(string $pscCode): bool
    {
        $statement = $this->pdo->prepare(
            'SELECT 1 FROM sealing_provider
              WHERE psc_code = :psc AND conformance_ok IS TRUE AND conformance_tested_at IS NOT NULL
              LIMIT 1'
        );
        $statement->execute([':psc' => $pscCode]);

        return $statement->fetchColumn() !== false;
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'production';
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @return array{
     *     code: string, psc_code: string, name: string, legal_name: string,
     *     dof_accredited_on: string|null, environment: string, endpoint: string,
     *     policy_oid: string|null, ca_chain_pem: string|null,
     *     auth_kind: string, auth_secret_ref: string|null, timeout_seconds: int
     * }
     *
     * @throws ProviderRefused
     */
    private function validated(array $fields): array
    {
        $code = self::requiredString($fields, 'code');
        $pscCode = self::requiredString($fields, 'psc_code', $code);
        $name = self::requiredString($fields, 'name');
        $legalName = self::requiredString($fields, 'legal_name');

        foreach (['code' => $code, 'psc_code' => $pscCode] as $label => $value) {
            if (preg_match(self::CODE_SHAPE, $value) !== 1) {
                throw new ProviderRefused(sprintf(
                    '%s inválido ("%s"): minúsculas, dígitos y guiones, empezando por letra o dígito',
                    $label,
                    $value,
                ));
            }
        }

        $environment = self::stringOrNull($fields['environment'] ?? null) ?? self::ENVIRONMENT_TEST;
        if (! in_array($environment, [self::ENVIRONMENT_TEST, self::ENVIRONMENT_PRODUCTION], true)) {
            throw new ProviderRefused(
                'entorno inválido ("' . $environment . '"): test o production'
            );
        }

        $endpoint = self::requiredString($fields, 'endpoint');
        if (preg_match(self::ENDPOINT_SHAPE, $endpoint) !== 1) {
            throw new ProviderRefused(
                'el endpoint tiene que ser una URL http(s) ("' . $endpoint . '"): no se acepta una ruta ni un fichero'
            );
        }
        if ($environment === self::ENVIRONMENT_PRODUCTION && ! str_starts_with($endpoint, 'https://')) {
            throw new ProviderRefused('un proveedor de producción tiene que ir por HTTPS: ' . $endpoint);
        }

        $policy = self::stringOrNull($fields['policy_oid'] ?? null);
        if ($policy !== null && preg_match(self::POLICY_OID_SHAPE, $policy) !== 1) {
            throw new ProviderRefused('policy_oid no es un OID válido: ' . $policy);
        }

        $authKind = self::stringOrNull($fields['auth_kind'] ?? null) ?? self::AUTH_NONE;
        if (! in_array($authKind, [self::AUTH_NONE, self::AUTH_BASIC, self::AUTH_MTLS, self::AUTH_IP_ALLOWLIST], true)) {
            throw new ProviderRefused(
                'auth_kind inválido ("' . $authKind . '"): none, basic, mtls o ip_allowlist'
            );
        }

        $secretRef = self::stringOrNull($fields['auth_secret_ref'] ?? null);
        if ($authKind === self::AUTH_NONE) {
            if ($secretRef !== null) {
                throw new ProviderRefused(
                    'auth_kind "none" con auth_secret_ref: o no hay secreto o se dice cómo se autentica'
                );
            }
        } else {
            if ($secretRef === null) {
                throw new ProviderRefused(
                    'auth_kind "' . $authKind . '" necesita auth_secret_ref con el NOMBRE del secreto'
                );
            }
            // Aquí se cierra la puerta a guardar la credencial en la base. Un valor
            // (`usuario:clave`, un token, una contraseña con minúsculas) no tiene esta forma.
            if (preg_match(self::SECRET_REF_SHAPE, $secretRef) !== 1) {
                throw new ProviderRefused(
                    'auth_secret_ref tiene que ser el NOMBRE del secreto (variable de entorno en mayúsculas, '
                    . 'por ejemplo OPENCLOCKIN_PSC_ACREDITADO_BASIC), nunca su valor: se recibió "'
                    . $secretRef . '"'
                );
            }
        }

        $chain = self::stringOrNull($fields['ca_chain_pem'] ?? null);
        if ($chain !== null && ! str_contains($chain, 'BEGIN CERTIFICATE')) {
            throw new ProviderRefused(
                'ca_chain_pem no parece una cadena PEM: no contiene «BEGIN CERTIFICATE». Sin su cadena, un '
                . 'sello de este proveedor no se podría verificar mañana'
            );
        }

        $timeout = $fields['timeout_seconds'] ?? 10;
        $timeout = is_numeric($timeout) ? (int) $timeout : 0;
        if ($timeout < 1 || $timeout > 120) {
            throw new ProviderRefused('timeout_seconds tiene que estar entre 1 y 120 segundos');
        }

        $dof = self::stringOrNull($fields['dof_accredited_on'] ?? null);
        if ($dof !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dof) !== 1) {
            throw new ProviderRefused('dof_accredited_on tiene que ser una fecha AAAA-MM-DD: ' . $dof);
        }

        return [
            'code' => $code,
            'psc_code' => $pscCode,
            'name' => $name,
            'legal_name' => $legalName,
            'dof_accredited_on' => $dof,
            'environment' => $environment,
            'endpoint' => $endpoint,
            'policy_oid' => $policy,
            'ca_chain_pem' => $chain,
            'auth_kind' => $authKind,
            'auth_secret_ref' => $secretRef,
            'timeout_seconds' => $timeout,
        ];
    }

    /**
     * Traduce la forma de autenticarse a lo que espera el transporte. El secreto se lee del
     * entorno aquí y no se guarda en ningún sitio: ni en la fila, ni en un log, ni en el
     * mensaje de error.
     *
     * @param array<string, mixed> $row
     *
     * @return array{authorization: string|null, ssl: array<string, string>}
     *
     * @throws TransportRefused
     */
    private function authOf(array $row): array
    {
        $kind = (string) $row['auth_kind'];
        $ref = self::stringOrNull($row['auth_secret_ref'] ?? null);

        if ($kind === self::AUTH_NONE) {
            return ['authorization' => null, 'ssl' => []];
        }

        if ($kind === self::AUTH_IP_ALLOWLIST) {
            // No se manda nada: la lista blanca la aplica el prestador sobre nuestra IP de
            // salida. Se registra para que conste que el acceso se limita así.
            return ['authorization' => null, 'ssl' => []];
        }

        $value = $ref === null ? false : getenv($ref);
        if ($value === false || trim($value) === '') {
            throw new TransportRefused(sprintf(
                'el proveedor "%s" se autentica con %s y el secreto "%s" no está en el entorno',
                (string) $row['code'],
                $kind,
                (string) $ref,
            ));
        }

        if ($kind === self::AUTH_BASIC) {
            if (! str_contains($value, ':')) {
                throw new TransportRefused(sprintf(
                    'el secreto "%s" del proveedor "%s" no tiene la forma usuario:clave',
                    (string) $ref,
                    (string) $row['code'],
                ));
            }

            return ['authorization' => 'Basic ' . base64_encode(trim($value)), 'ssl' => []];
        }

        // mTLS: el secreto apunta al PEM que lleva el certificado de cliente y su clave.
        $path = trim($value);
        if (! is_file($path)) {
            throw new TransportRefused(sprintf(
                'el certificado de cliente del proveedor "%s" no está donde dice el secreto "%s" (%s)',
                (string) $row['code'],
                (string) $ref,
                $path,
            ));
        }

        return ['authorization' => null, 'ssl' => ['local_cert' => $path]];
    }

    /**
     * @param array<string, mixed> $fields
     *
     * @throws ProviderRefused
     */
    private static function requiredString(array $fields, string $key, ?string $fallback = null): string
    {
        $value = self::stringOrNull($fields[$key] ?? null) ?? $fallback;
        if ($value === null || $value === '') {
            throw new ProviderRefused('falta el campo obligatorio "' . $key . '"');
        }

        return $value;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function normaliseRow(array $row): array
    {
        $row['timeout_seconds'] = (int) $row['timeout_seconds'];
        $row['active'] = self::asBool($row['active'] ?? false);
        $row['has_ca_chain'] = self::asBool($row['has_ca_chain'] ?? false);
        $row['conformance_ok'] = ($row['conformance_ok'] ?? null) === null
            ? null
            : self::asBool($row['conformance_ok']);

        return $row;
    }

    private static function asBool(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 'true' || $value === 1 || $value === '1';
    }
}
