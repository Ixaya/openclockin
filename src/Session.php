<?php

declare(strict_types=1);

namespace OpenClockIn;

use PDO;

/**
 * Sesión web, con el estado en PostgreSQL y el valor en una cookie.
 *
 * Lo que la cookie lleva es un token aleatorio de 32 bytes; en la base sólo está su
 * SHA-256. Consecuencia: leer la tabla no permite fabricar una cookie válida.
 *
 * La sesión se abre SIN identidad (`account_uid` NULL) porque el formulario de entrada
 * necesita su token CSRF antes de saber quién es. Al entrar se estrena token y CSRF: una
 * cookie anterior deja de valer (eso es lo que cierra la fijación de sesión).
 *
 * Esta clase no toca `header()` ni `setcookie()`: devuelve el valor y la capa HTTP decide
 * cómo se emite. Así se puede probar sin servidor web.
 */
final class Session
{
    public const COOKIE_NAME = 'oci_sesion';

    /** Ventana deslizante: cada visita estira la caducidad, con la hora de la base. */
    public const LIFETIME_SECONDS = 12 * 3600;

    private bool $deleted = false;

    private function __construct(
        private readonly PDO $pdo,
        private readonly string $uid,
        private string $csrfToken,
        private ?string $accountUid,
        private string $cookieValue,
        private bool $fresh,
    ) {
    }

    /** Lee la cookie de la petición; si no hay sesión viva, estrena una anónima. */
    public static function open(PDO $pdo, ?string $cookieValue): self
    {
        $cookieValue = trim((string) $cookieValue);

        if ($cookieValue !== '') {
            $statement = $pdo->prepare(
                'SELECT uid, csrf_token, account_uid
                   FROM session
                  WHERE token_hash = sha256(convert_to(:token, \'UTF8\'))
                    AND expires_at > now()'
            );
            $statement->execute([':token' => $cookieValue]);
            $row = $statement->fetch();

            if ($row !== false) {
                $pdo->prepare(
                    'UPDATE session
                        SET last_seen_at = now(),
                            expires_at = now() + make_interval(secs => :lifetime)
                      WHERE uid = :uid'
                )->execute([':lifetime' => self::LIFETIME_SECONDS, ':uid' => $row['uid']]);

                return new self(
                    $pdo,
                    (string) $row['uid'],
                    (string) $row['csrf_token'],
                    $row['account_uid'] === null ? null : (string) $row['account_uid'],
                    $cookieValue,
                    false,
                );
            }
        }

        return self::create($pdo);
    }

    private static function create(PDO $pdo): self
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));

        // Aprovechar el alta de una sesión para tirar las caducadas. Crear sesión sólo pasa
        // cuando el navegador no trae cookie, y el índice por `expires_at` lo hace barato;
        // sin esto la tabla crecería para siempre.
        $pdo->exec('DELETE FROM session WHERE expires_at < now()');

        $statement = $pdo->prepare(
            'INSERT INTO session (token_hash, csrf_token, expires_at)
             VALUES (sha256(convert_to(:token, \'UTF8\')), :csrf, now() + make_interval(secs => :lifetime))
             RETURNING uid'
        );
        $statement->execute([
            ':token' => $token,
            ':csrf' => $csrf,
            ':lifetime' => self::LIFETIME_SECONDS,
        ]);

        return new self($pdo, (string) $statement->fetchColumn(), $csrf, null, $token, true);
    }

    /** Valor que debe viajar en la cookie. */
    public function cookieValue(): string
    {
        return $this->cookieValue;
    }

    /** ¿Hay que emitir cookie? Sólo si la sesión es nueva, tras entrar o tras salir. */
    public function needsCookie(): bool
    {
        return $this->fresh && ! $this->deleted;
    }

    public function csrfToken(): string
    {
        return $this->csrfToken;
    }

    public function accountUid(): ?string
    {
        return $this->accountUid;
    }

    /** Comparación en tiempo constante del `_csrf` del formulario. */
    public function csrfIsValid(string $sent): bool
    {
        return $sent !== '' && hash_equals($this->csrfToken, $sent);
    }

    /** Entrar: token y CSRF nuevos sobre la misma fila; la cookie anterior queda muerta. */
    public function login(Actor $actor): void
    {
        $token = bin2hex(random_bytes(32));
        $csrf = bin2hex(random_bytes(32));

        $this->pdo->prepare(
            'UPDATE session
                SET token_hash = sha256(convert_to(:token, \'UTF8\')),
                    csrf_token = :csrf,
                    account_uid = :account,
                    expires_at = now() + make_interval(secs => :lifetime)
              WHERE uid = :uid'
        )->execute([
            ':token' => $token,
            ':csrf' => $csrf,
            ':account' => $actor->accountUid,
            ':lifetime' => self::LIFETIME_SECONDS,
            ':uid' => $this->uid,
        ]);

        $this->cookieValue = $token;
        $this->csrfToken = $csrf;
        $this->accountUid = $actor->accountUid;
        $this->fresh = true;
    }

    /** Salir: la fila desaparece, así que la cookie que la apuntaba ya no abre nada. */
    public function logout(): void
    {
        $this->pdo->prepare('DELETE FROM session WHERE uid = :uid')->execute([':uid' => $this->uid]);
        $this->accountUid = null;
        $this->deleted = true;
    }
}
