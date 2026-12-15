<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use InvalidArgumentException;
use OpenClockIn\Actor;
use OpenClockIn\Auth;
use OpenClockIn\Role;
use OpenClockIn\Session;
use OpenClockIn\Staff;
use PDOException;

/**
 * Alta de personas y centros: la cuenta se crea con su persona, desactivar no borra y
 * restablecer una contraseña cierra las sesiones que estuvieran abiertas.
 */
final class StaffTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    public function testThePersonAndTheAccountAreCreatedInOneGo(): void
    {
        $this->staff()->createWorker('EMP-002', 'Trabajador de Prueba', '', Role::Supervisor, self::PASSWORD, '4321');

        $worker = $this->workerRow('EMP-002');
        self::assertTrue($worker['active']);
        self::assertSame('supervisor', $worker['role']);
        self::assertSame('EMP-002', $worker['login'], 'sin código de acceso se usa el del trabajador');
        self::assertTrue($worker['has_pin']);

        $actor = (new Auth($this->database->pdo()))->authenticate('EMP-002', self::PASSWORD);
        self::assertSame(Role::Supervisor, $actor->role);
        self::assertSame('EMP-002', $actor->workerCode);
    }

    public function testTheLoginCodeCanDifferFromTheWorkerCode(): void
    {
        $this->staff()->createWorker('EMP-003', 'Trabajadora de Prueba', 'emp-003@ejemplo.test', Role::Worker, self::PASSWORD);

        self::assertSame('emp-003@ejemplo.test', $this->workerRow('EMP-003')['login']);
        self::assertSame('EMP-003', (new Auth($this->database->pdo()))->authenticate('emp-003@ejemplo.test', self::PASSWORD)->workerCode);
    }

    public function testADuplicateCodeLeavesNoHalfCreatedWorker(): void
    {
        $this->staff()->createWorker('EMP-004', 'Primera Persona', '', Role::Worker, self::PASSWORD);

        try {
            $this->staff()->createWorker('EMP-004', 'Segunda Persona', '', Role::Worker, self::PASSWORD);
            self::fail('la base debía rechazar el código repetido');
        } catch (PDOException $e) {
            self::assertSame('23505', $e->getCode(), 'violación de unicidad');
        }

        self::assertSame(1, $this->countRows('SELECT count(*) FROM worker WHERE code = \'EMP-004\''));
        self::assertSame(1, $this->countRows('SELECT count(*) FROM account WHERE code = \'EMP-004\''));
    }

    public function testAnInvalidCodeIsRejectedBeforeTouchingTheDatabase(): void
    {
        try {
            $this->staff()->createWorker('con espacio', 'Persona', '', Role::Worker, self::PASSWORD);
            self::fail('un código con espacios no es un código');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('código del trabajador', $e->getMessage());
        }

        self::assertSame(0, $this->countRows("SELECT count(*) FROM worker WHERE code = 'con espacio'"));
    }

    public function testTheTerminalPinIsExactlyFourDigits(): void
    {
        foreach (['123', '12345', 'abcd'] as $bad) {
            try {
                $this->staff()->createWorker('EMP-005', 'Persona', '', Role::Worker, self::PASSWORD, $bad);
                self::fail('el PIN "' . $bad . '" no son 4 dígitos');
            } catch (InvalidArgumentException $e) {
                self::assertSame('El PIN del terminal son 4 dígitos.', $e->getMessage());
            }
        }

        $this->staff()->createWorker('EMP-005', 'Persona', '', Role::Worker, self::PASSWORD, '1234');
        self::assertTrue($this->workerRow('EMP-005')['has_pin']);
    }

    public function testAShortPasswordIsRejected(): void
    {
        try {
            $this->staff()->createWorker('EMP-006', 'Persona', '', Role::Worker, 'corta');
            self::fail('una contraseña de 5 caracteres no vale');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('al menos', $e->getMessage());
        }

        self::assertSame(0, $this->countRows("SELECT count(*) FROM worker WHERE code = 'EMP-006'"));
    }

    public function testDeactivatingAWorkerKeepsTheRowAndComesBack(): void
    {
        $this->staff()->setWorkerActive('EMP-001', false);
        self::assertFalse($this->workerRow('EMP-001')['active']);
        self::assertSame(1, $this->countRows("SELECT count(*) FROM worker WHERE code = 'EMP-001'"), 'desactivar no borra');

        $this->staff()->setWorkerActive('EMP-001', true);
        self::assertTrue($this->workerRow('EMP-001')['active']);
    }

    public function testDeactivatingAnUnknownWorkerIsAnError(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->staff()->setWorkerActive('NO-EXISTE', false);
    }

    public function testSitesAreCreatedListedAndDeactivated(): void
    {
        $this->staff()->createSite('MTY-02', 'Planta Dos', 'America/Monterrey');

        $sites = array_column($this->staff()->sites(), null, 'code');
        self::assertTrue($sites['MTY-02']['active']);
        self::assertSame('America/Monterrey', $sites['MTY-02']['timezone']);

        $this->staff()->setSiteActive('MTY-02', false);
        $sites = array_column($this->staff()->sites(), null, 'code');
        self::assertFalse($sites['MTY-02']['active']);
        self::assertTrue($sites['MTY-01']['active'], 'desactivar un centro no toca a los demás');
    }

    public function testAnUnknownTimezoneIsRejected(): void
    {
        try {
            $this->staff()->createSite('MTY-03', 'Planta Tres', 'America/Marte');
            self::fail('esa zona horaria no existe');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Zona horaria desconocida', $e->getMessage());
        }
    }

    public function testResettingThePasswordUnlocksAndClosesTheOpenSessions(): void
    {
        $pdo = $this->database->pdo();
        $auth = new Auth($pdo);
        $this->database->seedAccount('EMP-001', 'clave-vieja', 'worker');

        for ($i = 1; $i <= Auth::MAX_FAILED_ATTEMPTS; $i++) {
            try {
                $auth->authenticate('EMP-001', 'mala');
            } catch (\OpenClockIn\LoginRejected) {
                // se busca el bloqueo, no el motivo
            }
        }

        $actor = $this->actorOf('EMP-001');
        $session = Session::open($pdo, null);
        $session->login($actor);
        self::assertSame(1, $this->countRows('SELECT count(*) FROM session WHERE account_uid IS NOT NULL'));

        $this->staff()->setPassword('EMP-001', 'clave-nueva');

        self::assertSame(0, $this->countRows('SELECT count(*) FROM session WHERE account_uid IS NOT NULL'), 'la contraseña vieja no debe seguir viva en una sesión abierta');
        self::assertSame(0, $this->countRows("SELECT failed_attempts FROM account WHERE code = 'EMP-001'"));

        $renewed = $auth->authenticate('EMP-001', 'clave-nueva');
        self::assertSame('EMP-001', $renewed->workerCode);
    }

    public function testAPersonCannotEndUpWithTwoAccounts(): void
    {
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');

        $rejected = false;
        try {
            $this->database->pdo()->exec(
                "INSERT INTO account (worker_id, code, role, password_hash)
                 SELECT uid, 'EMP-001-bis', 'worker', 'x' FROM worker WHERE code = 'EMP-001'"
            );
        } catch (PDOException) {
            $rejected = true;
        }

        self::assertTrue($rejected, 'una persona, una cuenta: dos harían salir la lista duplicada');
    }

    public function testThePinCanBeReset(): void
    {
        $this->staff()->createWorker('EMP-007', 'Persona', '', Role::Worker, self::PASSWORD, '1111');
        $this->staff()->setPin('EMP-007', '2222');

        $statement = $this->database->pdo()->query("SELECT pin_hash FROM account WHERE code = 'EMP-007'");
        $hash = (string) $statement->fetchColumn();

        self::assertTrue(password_verify('2222', $hash));
        self::assertFalse(password_verify('1111', $hash));
    }

    private function staff(): Staff
    {
        return new Staff($this->database->pdo());
    }

    /** @return array{code: string, full_name: string, active: bool, role: string|null, login: string|null, has_pin: bool} */
    private function workerRow(string $code): array
    {
        $workers = array_column($this->staff()->workers(), null, 'code');
        self::assertArrayHasKey($code, $workers);

        return $workers[$code];
    }

    private function actorOf(string $code): Actor
    {
        $statement = $this->database->pdo()->prepare('SELECT uid FROM account WHERE code = :code');
        $statement->execute([':code' => $code]);

        return new Actor((string) $statement->fetchColumn(), $code, Role::Worker, $code);
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
