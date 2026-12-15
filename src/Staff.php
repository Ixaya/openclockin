<?php

declare(strict_types=1);

namespace OpenClockIn;

use DateTimeZone;
use InvalidArgumentException;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Alta y baja de personas y centros de trabajo (rol administrador).
 *
 * Da de alta en una sola transacción: la persona (`worker`) y su cuenta de acceso
 * (`account`). Si el código está repetido, la base rechaza y no queda media alta.
 *
 * Nada de aquí borra: desactivar es poner `active` en falso, porque un trabajador con
 * marcas en el libro no puede desaparecer (sus marcas están hasheadas con su código).
 */
final class Staff
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array{code: string, full_name: string, active: bool, role: string|null, login: string|null, has_pin: bool}>
     */
    public function workers(): array
    {
        $rows = $this->pdo->query(
            'SELECT w.code, w.full_name, w.active::int AS is_active,
                    a.role, a.code AS login, (a.pin_hash IS NOT NULL)::int AS has_pin
               FROM worker w
               LEFT JOIN account a ON a.worker_id = w.uid
              ORDER BY w.code'
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'full_name' => (string) $row['full_name'],
            'active' => (int) $row['is_active'] === 1,
            'role' => $row['role'] === null ? null : (string) $row['role'],
            'login' => $row['login'] === null ? null : (string) $row['login'],
            'has_pin' => (int) $row['has_pin'] === 1,
        ], $rows);
    }

    /** @return list<array{code: string, name: string, timezone: string, active: bool}> */
    public function sites(): array
    {
        $rows = $this->pdo->query(
            'SELECT code, name, timezone, active::int AS is_active FROM site ORDER BY code'
        )->fetchAll();

        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'timezone' => (string) $row['timezone'],
            'active' => (int) $row['is_active'] === 1,
        ], $rows);
    }

    /**
     * Alta completa: persona + cuenta. El código de acceso, si viene vacío, es el mismo
     * que el del trabajador (lo normal en una instalación pequeña).
     */
    public function createWorker(
        string $code,
        string $fullName,
        string $loginCode,
        Role $role,
        string $password,
        string $pin = '',
    ): void {
        $code = trim($code);
        $fullName = trim($fullName);
        $loginCode = trim($loginCode) === '' ? $code : trim($loginCode);

        PunchRecord::assertCode($code, 'código del trabajador');
        if ($fullName === '') {
            throw new InvalidArgumentException('El nombre no puede estar vacío.');
        }
        self::assertAccountCode($loginCode);
        if ($pin !== '') {
            self::assertPin($pin);
        }

        $passwordHash = Auth::hash($password);
        $pinHash = $pin === '' ? null : password_hash($pin, PASSWORD_DEFAULT);

        $this->pdo->beginTransaction();
        try {
            $statement = $this->pdo->prepare(
                'INSERT INTO worker (code, full_name) VALUES (:code, :full_name) RETURNING uid'
            );
            $statement->execute([':code' => $code, ':full_name' => $fullName]);
            $workerUid = (string) $statement->fetchColumn();

            $this->pdo->prepare(
                'INSERT INTO account (worker_id, code, role, password_hash, pin_hash)
                 VALUES (:worker_id, :code, :role, :password_hash, :pin_hash)'
            )->execute([
                ':worker_id' => $workerUid,
                ':code' => $loginCode,
                ':role' => $role->value,
                ':password_hash' => $passwordHash,
                ':pin_hash' => $pinHash,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function createSite(string $code, string $name, string $timezone): void
    {
        $code = trim($code);
        $name = trim($name);
        $timezone = trim($timezone);

        PunchRecord::assertCode($code, 'código del centro');
        if ($name === '') {
            throw new InvalidArgumentException('El nombre del centro no puede estar vacío.');
        }
        if (! in_array($timezone, DateTimeZone::listIdentifiers(), true)) {
            throw new InvalidArgumentException(sprintf(
                'Zona horaria desconocida: "%s" (usa una de IANA, por ejemplo America/Monterrey).',
                $timezone,
            ));
        }

        $this->pdo->prepare('INSERT INTO site (code, name, timezone) VALUES (:code, :name, :timezone)')
            ->execute([':code' => $code, ':name' => $name, ':timezone' => $timezone]);
    }

    public function setWorkerActive(string $code, bool $active): void
    {
        $statement = $this->pdo->prepare('UPDATE worker SET active = :active WHERE code = :code');
        $statement->execute([':active' => $active ? 1 : 0, ':code' => trim($code)]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('No existe ese trabajador.');
        }
    }

    public function setSiteActive(string $code, bool $active): void
    {
        $statement = $this->pdo->prepare('UPDATE site SET active = :active WHERE code = :code');
        $statement->execute([':active' => $active ? 1 : 0, ':code' => trim($code)]);
        if ($statement->rowCount() === 0) {
            throw new InvalidArgumentException('No existe ese centro de trabajo.');
        }
    }

    /**
     * Restablecer la contraseña es del administrador: la v1 no manda correo. Al hacerlo se
     * borran los intentos fallidos y el bloqueo, y se cierran las sesiones abiertas de esa
     * cuenta, porque quien cambia una contraseña espera que la anterior deje de servir.
     */
    public function setPassword(string $workerCode, string $password): void
    {
        $accountUid = $this->accountUidFor(trim($workerCode));
        $hash = Auth::hash($password);

        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE account
                    SET password_hash = :hash, failed_attempts = 0, locked_until = NULL
                  WHERE uid = :uid'
            )->execute([':hash' => $hash, ':uid' => $accountUid]);

            $this->pdo->prepare('DELETE FROM session WHERE account_uid = :uid')
                ->execute([':uid' => $accountUid]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** PIN del terminal: exactamente 4 dígitos, como la pantalla ya implementada. */
    public function setPin(string $workerCode, string $pin): void
    {
        self::assertPin($pin);
        $accountUid = $this->accountUidFor(trim($workerCode));

        $this->pdo->prepare('UPDATE account SET pin_hash = :hash WHERE uid = :uid')
            ->execute([':hash' => password_hash($pin, PASSWORD_DEFAULT), ':uid' => $accountUid]);
    }

    public static function assertPin(string $pin): void
    {
        if (preg_match('/^\d{4}$/', $pin) !== 1) {
            throw new InvalidArgumentException('El PIN del terminal son 4 dígitos.');
        }
    }

    public static function assertAccountCode(string $code): void
    {
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._@+-]{0,127}$/', $code) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Código de acceso inválido: "%s" (letras, dígitos y . _ @ + -, sin espacios).',
                $code,
            ));
        }
    }

    private function accountUidFor(string $workerCode): string
    {
        $statement = $this->pdo->prepare(
            'SELECT a.uid FROM account a JOIN worker w ON w.uid = a.worker_id WHERE w.code = :code'
        );
        $statement->execute([':code' => $workerCode]);
        $uid = $statement->fetchColumn();

        if ($uid === false) {
            throw new RuntimeException('Esa persona no tiene cuenta de acceso: ' . $workerCode);
        }

        return (string) $uid;
    }
}
