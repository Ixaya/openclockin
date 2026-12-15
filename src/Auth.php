<?php

declare(strict_types=1);

namespace OpenClockIn;

use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Acceso por contraseña: verificación, contador de intentos y bloqueo.
 *
 * Dos reglas que no se negocian:
 *   * La contraseña no se guarda nunca; sólo `password_hash()`, y se comprueba con
 *     `password_verify()`. Si alguien lee la tabla no obtiene credenciales.
 *   * La hora del bloqueo y del último acceso la pone PostgreSQL (`now()`). El reloj del
 *     proceso web no decide nada, igual que con la hora de una marca.
 *
 * La contraseña se verifica SIEMPRE antes de mirar si la cuenta está activa: así el
 * mensaje «sin permiso» no sirve para descubrir qué códigos existen.
 */
final class Auth
{
    /** Fallos consecutivos antes del bloqueo, los mismos que el terminal: cinco. */
    public const MAX_FAILED_ATTEMPTS = 5;

    /** Duración del bloqueo, aplicada por PostgreSQL con `now() + interval`. */
    public const LOCK_MINUTES = 5;

    public const PASSWORD_MIN_LENGTH = 8;

    /** bcrypt ignora lo que pase de 72 bytes: aceptar más daría una seguridad que no hay. */
    public const PASSWORD_MAX_BYTES = 72;

    /**
     * Hash de un valor que nadie conoce. Cuando el código de acceso no existe se verifica
     * contra él: cuesta lo mismo que una verificación real, así que el tiempo de respuesta
     * no delata qué cuentas están dadas de alta.
     */
    private const DUMMY_HASH = '$2y$12$ssQ1XspQeHbcTzCWlT5YhOOhIlNzJe34nSqqcfuaW3upJP0QHcrVu';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function hash(string $password): string
    {
        self::assertPassword($password);

        return password_hash($password, PASSWORD_DEFAULT)
            ?: throw new RuntimeException('No se pudo calcular el hash de la contraseña');
    }

    public static function assertPassword(string $password): void
    {
        if (strlen($password) < self::PASSWORD_MIN_LENGTH) {
            throw new InvalidArgumentException(sprintf(
                'La contraseña necesita al menos %d caracteres.',
                self::PASSWORD_MIN_LENGTH,
            ));
        }
        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'La contraseña no puede pasar de %d bytes.',
                self::PASSWORD_MAX_BYTES,
            ));
        }
    }

    /**
     * Devuelve quién es, o lanza LoginRejected con el motivo.
     *
     * @throws LoginRejected
     */
    public function authenticate(string $code, string $password): Actor
    {
        $code = trim($code);
        if ($code === '' || $password === '') {
            throw LoginRejected::credentials();
        }

        $statement = $this->pdo->prepare(
            'SELECT a.uid, a.code, a.role, a.password_hash, a.active::int AS is_active,
                    (a.locked_until IS NOT NULL AND a.locked_until > now())::int AS is_locked,
                    w.code AS worker_code, w.active::int AS worker_active
               FROM account a
               LEFT JOIN worker w ON w.uid = a.worker_id
              WHERE a.code = :code'
        );
        $statement->execute([':code' => $code]);
        $row = $statement->fetch();

        if ($row === false) {
            password_verify($password, self::DUMMY_HASH);
            throw LoginRejected::credentials();
        }

        if ((int) $row['is_locked'] === 1) {
            throw LoginRejected::locked();
        }

        if (! password_verify($password, (string) $row['password_hash'])) {
            $this->registerFailure((string) $row['uid']);
            throw LoginRejected::credentials();
        }

        // La contraseña es correcta: ahora sí tiene sentido decir que la cuenta no vale.
        if ((int) $row['is_active'] !== 1) {
            throw LoginRejected::inactive();
        }
        if ($row['worker_code'] !== null && (int) $row['worker_active'] !== 1) {
            throw LoginRejected::inactive();
        }

        $this->pdo
            ->prepare('UPDATE account SET failed_attempts = 0, locked_until = NULL, last_login_at = now() WHERE uid = :uid')
            ->execute([':uid' => $row['uid']]);

        return new Actor(
            (string) $row['uid'],
            (string) $row['code'],
            Role::parse((string) $row['role']),
            $row['worker_code'] === null ? null : (string) $row['worker_code'],
        );
    }

    /**
     * El actor de una sesión ya abierta, leído de la base en cada petición: si a alguien
     * se le desactiva la cuenta, su siguiente petición ya no vale aunque su cookie siga.
     */
    public function actorFor(?string $accountUid): ?Actor
    {
        if ($accountUid === null || $accountUid === '') {
            return null;
        }

        $statement = $this->pdo->prepare(
            'SELECT a.uid, a.code, a.role, a.active::int AS is_active,
                    w.code AS worker_code, w.active::int AS worker_active
               FROM account a
               LEFT JOIN worker w ON w.uid = a.worker_id
              WHERE a.uid = :uid'
        );
        $statement->execute([':uid' => $accountUid]);
        $row = $statement->fetch();

        if ($row === false || (int) $row['is_active'] !== 1) {
            return null;
        }
        if ($row['worker_code'] !== null && (int) $row['worker_active'] !== 1) {
            return null;
        }

        return new Actor(
            (string) $row['uid'],
            (string) $row['code'],
            Role::parse((string) $row['role']),
            $row['worker_code'] === null ? null : (string) $row['worker_code'],
        );
    }

    private function registerFailure(string $accountUid): void
    {
        // El bloqueo se escribe con la hora de la base. `failed_attempts` en el CASE es el
        // valor ANTERIOR al incremento, por eso el umbral va uno por debajo del máximo.
        $statement = $this->pdo->prepare(
            'UPDATE account
                SET failed_attempts = failed_attempts + 1,
                    locked_until = CASE WHEN failed_attempts >= :threshold
                                        THEN now() + make_interval(mins => :window)
                                        ELSE locked_until END
              WHERE uid = :uid'
        );
        $statement->execute([
            ':threshold' => self::MAX_FAILED_ATTEMPTS - 1,
            ':window' => self::LOCK_MINUTES,
            ':uid' => $accountUid,
        ]);
    }
}
