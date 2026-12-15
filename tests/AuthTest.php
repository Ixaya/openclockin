<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Auth;
use OpenClockIn\LoginRejected;
use OpenClockIn\Role;

/**
 * Criterios de aceptación de la contraseña: entra quien sabe la contraseña, no entra quien
 * no la sabe, y a la quinta vez la cuenta se bloquea. El hash nunca es la contraseña.
 */
final class AuthTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database
            ->seedAccount('EMP-001', self::PASSWORD, 'worker')
            ->seedAdmin('admin@ixaya.test', self::PASSWORD);
    }

    public function testTheRightPasswordGrantsTheActorThatTheDatabaseSaysItIs(): void
    {
        $actor = $this->auth()->authenticate('EMP-001', self::PASSWORD);

        self::assertSame('EMP-001', $actor->workerCode);
        self::assertSame('EMP-001', $actor->code);
        self::assertSame(Role::Worker, $actor->role);
        self::assertFalse($actor->canAdminister());
    }

    public function testAnAdministratorWithoutAWorkerCanEnter(): void
    {
        $actor = $this->auth()->authenticate('admin@ixaya.test', self::PASSWORD);

        self::assertSame(Role::Admin, $actor->role);
        self::assertNull($actor->workerCode);
        self::assertTrue($actor->canAdminister());
    }

    public function testTheWrongPasswordIsRejectedAndCounted(): void
    {
        $this->assertRejected('EMP-001', 'otra-cosa', LoginRejected::CREDENTIALS);

        self::assertSame(1, $this->failedAttempts('EMP-001'), 'el intento fallido tiene que contarse');
    }

    public function testAnUnknownCodeIsRejectedLikeAWrongPassword(): void
    {
        $this->assertRejected('NO-EXISTE', self::PASSWORD, LoginRejected::CREDENTIALS);
    }

    public function testTheAccountLocksAfterFiveFailedAttempts(): void
    {
        for ($i = 1; $i <= Auth::MAX_FAILED_ATTEMPTS; $i++) {
            $this->assertRejected('EMP-001', 'mala', LoginRejected::CREDENTIALS);
        }

        self::assertSame(Auth::MAX_FAILED_ATTEMPTS, $this->failedAttempts('EMP-001'));

        // Con la contraseña buena tampoco se entra: el bloqueo manda sobre la contraseña.
        $this->assertRejected('EMP-001', self::PASSWORD, LoginRejected::LOCKED);
    }

    public function testTheLockIsWrittenByTheDatabaseWithItsOwnClock(): void
    {
        for ($i = 1; $i <= Auth::MAX_FAILED_ATTEMPTS; $i++) {
            $this->assertRejected('EMP-001', 'mala', LoginRejected::CREDENTIALS);
        }

        $statement = $this->database->pdo()->query(
            "SELECT (locked_until > now() AND locked_until <= now() + make_interval(mins => "
            . (Auth::LOCK_MINUTES + 1) . "))::int AS vigente FROM account WHERE code = 'EMP-001'"
        );

        self::assertSame(1, (int) $statement->fetchColumn(), 'el fin del bloqueo lo pone PostgreSQL, no el proceso web');
    }

    public function testTheLockExpiresAndTheCounterStartsOver(): void
    {
        for ($i = 1; $i <= Auth::MAX_FAILED_ATTEMPTS; $i++) {
            $this->assertRejected('EMP-001', 'mala', LoginRejected::CREDENTIALS);
        }

        // Se adelanta el reloj de la base: el bloqueo tiene que soltarse solo.
        $this->database->pdo()->exec("UPDATE account SET locked_until = now() - interval '1 minute' WHERE code = 'EMP-001'");

        $actor = $this->auth()->authenticate('EMP-001', self::PASSWORD);

        self::assertSame('EMP-001', $actor->workerCode);
        self::assertSame(0, $this->failedAttempts('EMP-001'));
        self::assertNull($this->lockedUntil('EMP-001'));
    }

    public function testThePasswordIsStoredOnlyAsAHash(): void
    {
        $statement = $this->database->pdo()->query("SELECT password_hash FROM account WHERE code = 'EMP-001'");
        $hash = (string) $statement->fetchColumn();

        self::assertNotSame(self::PASSWORD, $hash);
        self::assertStringStartsWith('$2y$', $hash, 'bcrypt, no texto plano');
        self::assertTrue(password_verify(self::PASSWORD, $hash));
    }

    public function testADeactivatedWorkerCannotEnterEvenWithTheRightPassword(): void
    {
        $this->database->pdo()->exec("UPDATE worker SET active = false WHERE code = 'EMP-001'");

        $this->assertRejected('EMP-001', self::PASSWORD, LoginRejected::INACTIVE);
    }

    public function testADeactivatedAccountCannotEnter(): void
    {
        $this->database->pdo()->exec("UPDATE account SET active = false WHERE code = 'EMP-001'");

        $this->assertRejected('EMP-001', self::PASSWORD, LoginRejected::INACTIVE);
    }

    public function testDeactivatingAWorkerKillsTheSessionOnTheNextRequest(): void
    {
        $auth = $this->auth();
        $actor = $auth->authenticate('EMP-001', self::PASSWORD);
        self::assertNotNull($auth->actorFor($actor->accountUid));

        $this->database->pdo()->exec("UPDATE worker SET active = false WHERE code = 'EMP-001'");

        self::assertNull($auth->actorFor($actor->accountUid), 'el rol se lee de la base en cada petición');
    }

    private function auth(): Auth
    {
        return new Auth($this->database->pdo());
    }

    private function assertRejected(string $code, string $password, string $reason): void
    {
        try {
            $this->auth()->authenticate($code, $password);
            self::fail(sprintf('«%s» no debía entrar con esa contraseña', $code));
        } catch (LoginRejected $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    private function failedAttempts(string $code): int
    {
        $statement = $this->database->pdo()->prepare('SELECT failed_attempts FROM account WHERE code = :code');
        $statement->execute([':code' => $code]);

        return (int) $statement->fetchColumn();
    }

    private function lockedUntil(string $code): ?string
    {
        $statement = $this->database->pdo()->prepare('SELECT locked_until FROM account WHERE code = :code');
        $statement->execute([':code' => $code]);
        $value = $statement->fetchColumn();

        return $value === false || $value === null ? null : (string) $value;
    }
}
