<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use InvalidArgumentException;
use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\Auth;
use OpenClockIn\Ledger;
use OpenClockIn\PunchReader;
use OpenClockIn\Role;

/**
 * Criterio de aceptación: un trabajador no lee las marcas de otro `worker_code`.
 *
 * La comprobación vive en la consulta y no en la plantilla, porque una plantilla puede
 * olvidarse y una consulta no.
 */
final class PunchReaderTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    public function testAWorkerReadsOnlyTheirOwnPunches(): void
    {
        $this->seedSecondWorker();
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($this->newUid()));
        $ledger->appendPunch($this->punch($this->newUid(), workerCode: 'EMP-002'));

        $punches = $this->reader()->recent($this->actorFor('EMP-001', Role::Worker));

        self::assertCount(1, $punches);
        self::assertSame('EMP-001', $punches[0]['worker_code']);
        self::assertSame('in', $punches[0]['kind']);
        self::assertFalse($punches[0]['sealed'], 'sin PSC no hay constancia: la marca está en cola');
    }

    public function testAWorkerCannotAskForAnotherWorkerCode(): void
    {
        $this->expectException(AccessDenied::class);

        $this->reader()->recent($this->actorFor('EMP-001', Role::Worker), 'EMP-002');
    }

    public function testASupervisorCanReadAnotherWorkerCode(): void
    {
        $this->seedSecondWorker();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->newUid(), workerCode: 'EMP-002'));

        $punches = $this->reader()->recent($this->actorFor('EMP-001', Role::Supervisor), 'EMP-002');

        self::assertCount(1, $punches);
        self::assertSame('EMP-002', $punches[0]['worker_code']);
    }

    public function testAnAdministratorWithoutAWorkerMustSayWhosePunchesTheyWant(): void
    {
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);
        $admin = $this->actorFor('admin@ixaya.test', Role::Admin, null);

        try {
            $this->reader()->recent($admin);
            self::fail('sin persona enlazada no hay «marcas propias» que devolver');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('no está enlazada', $e->getMessage());
        }

        (new Ledger($this->database->pdo()))->appendPunch($this->punch($this->newUid()));
        self::assertCount(1, $this->reader()->recent($admin, 'EMP-001'));
    }

    private function reader(): PunchReader
    {
        return new PunchReader($this->database->pdo());
    }

    private function actorFor(string $login, Role $role, ?string $workerCode = null): Actor
    {
        $exists = $this->database->pdo()->prepare('SELECT 1 FROM account WHERE code = :code');
        $exists->execute([':code' => $login]);

        if ($exists->fetchColumn() === false) {
            if ($role === Role::Admin) {
                $this->database->seedAdmin($login, self::PASSWORD);
            } else {
                $this->database->seedAccount('EMP-001', self::PASSWORD, $role->value, $login);
            }
        }

        $statement = $this->database->pdo()->prepare('SELECT uid FROM account WHERE code = :code');
        $statement->execute([':code' => $login]);

        return new Actor(
            (string) $statement->fetchColumn(),
            $login,
            $role,
            $workerCode ?? ($role === Role::Admin ? null : 'EMP-001'),
        );
    }

    /** Una segunda persona, para comprobar que un trabajador no ve las marcas de otro. */
    private function seedSecondWorker(string $code = 'EMP-002'): void
    {
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => $code, ':name' => 'Segunda Persona de Prueba']);
    }
}
