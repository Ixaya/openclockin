<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use OpenClockIn\Actor;
use OpenClockIn\Fichaje;
use OpenClockIn\FichajeRechazado;
use OpenClockIn\Ledger;
use OpenClockIn\Role;
use OpenClockIn\Staff;

/**
 * El eslabón que faltaba, a nivel de dominio: `POST /fichar` escribe en el libro real.
 *
 * Lo que estas pruebas fijan, y es lo que la tarjeta pide:
 *  · la marca entra por `Ledger::appendPunch()` con su documento canónico v1 y su hash;
 *  · la hora la pone PostgreSQL y no el llamador;
 *  · el día de trabajo es el del calendario del centro, no el de UTC;
 *  · un envío repetido (`_idem`, o mismo tipo dentro de 60 s) devuelve la marca que ya
 *    existe y no crea otra — en un libro append-only, una marca de más no se puede borrar.
 *
 * Sin datos de personas reales: EMP-001, MTY-01 y nombres evidentemente de prueba.
 */
final class FichajeTest extends LedgerTestCase
{
    public function testAPunchLandsInTheLedgerWithItsCanonicalDocumentAndHash(): void
    {
        $result = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-0001');

        self::assertFalse($result['duplicada']);
        $row = $this->punchRow($result['uid']);

        self::assertSame('in', $row['kind']);
        self::assertSame('web', $row['origin']);
        self::assertSame('EMP-001', $row['worker_code']);
        self::assertSame('MTY-01', $row['site_code']);

        /** @var array<string, mixed> $document */
        $document = json_decode($row['canonical'], true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(
            ['canon', 'kind', 'occurred_at', 'origin', 'punch_uid', 'shift_date', 'site_code', 'supersedes', 'worker_code'],
            array_keys($document),
            'la forma canónica v1 no se toca: nueve campos con las claves ordenadas por bytes',
        );
        self::assertSame('openclockin/punch/v1', $document['canon']);
        self::assertSame($result['uid'], $document['punch_uid']);
        self::assertSame($result['occurred_at'], $document['occurred_at']);
        self::assertSame('in', $document['kind']);
        self::assertSame('web', $document['origin']);
        self::assertSame('MTY-01', $document['site_code']);
        self::assertSame('EMP-001', $document['worker_code']);
        self::assertNull($document['supersedes']);

        self::assertSame(hash('sha256', $row['canonical']), $row['record_hash'], 'la huella es el SHA-256 del documento guardado');
        self::assertSame($result['hash'], $row['record_hash']);
        self::assertSame($row['shift_date'], $document['shift_date']);
    }

    public function testTheSameIdemTwiceIsTheSameMarkAndWritesOne(): void
    {
        $first = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-repetido');
        $second = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-repetido');

        self::assertSame($first['uid'], $second['uid'], 'el doble clic contesta la misma marca');
        self::assertSame($first['hash'], $second['hash']);
        self::assertFalse($first['duplicada']);
        self::assertTrue($second['duplicada']);

        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch_idem'));
    }

    public function testAFreshIdemInsideTheWindowStillReturnsTheExistingMark(): void
    {
        $first = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-1');
        // Otro idem (por ejemplo, el formulario se volvió a pintar): la ventana de 60 s es
        // la que corta el doble envío, y la clave nueva aprende a qué marca contesta.
        $second = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-2');

        self::assertSame($first['uid'], $second['uid']);
        self::assertTrue($second['duplicada']);
        self::assertSame(1, $this->countRows('SELECT count(*) FROM punch'));
        self::assertSame(
            2,
            $this->countRows('SELECT count(*) FROM punch_idem WHERE punch_uid = \'' . $first['uid'] . '\''),
        );
    }

    public function testTheWindowIsPerKindAndOnlyCoversSixtySeconds(): void
    {
        $ledger = new Ledger($this->database->pdo());
        $recentOut = $this->newUid();
        $oldBreak = $this->newUid();
        $ledger->appendPunch($this->punch($recentOut, $this->ago('30 seconds'), 'out'));
        $ledger->appendPunch($this->punch($oldBreak, $this->ago('90 seconds'), 'break_start'));

        $sameKindInside = $this->fichaje()->registrar($this->actor(), 'salida', 'idem-salida');
        self::assertSame($recentOut, $sameKindInside['uid'], 'mismo tipo, 30 s: es la misma marca');
        self::assertTrue($sameKindInside['duplicada']);

        $otherKind = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-entrada');
        self::assertNotSame($recentOut, $otherKind['uid'], 'otro tipo no es un duplicado');
        self::assertFalse($otherKind['duplicada']);

        $outsideWindow = $this->fichaje()->registrar($this->actor(), 'pausa_inicio', 'idem-pausa');
        self::assertNotSame($oldBreak, $outsideWindow['uid'], 'mismo tipo pero 90 s: fuera de la ventana');
        self::assertFalse($outsideWindow['duplicada']);
    }

    public function testTheInstantIsTheDatabaseClockNotTheCallers(): void
    {
        $before = $this->nowInDatabase();
        $result = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-hora');
        $after = $this->nowInDatabase();

        $occurred = new DateTimeImmutable($result['occurred_at']);
        self::assertGreaterThanOrEqual($before, $occurred, 'la marca no puede ser anterior al now() previo');
        self::assertLessThanOrEqual($after, $occurred, 'ni posterior al siguiente');

        $row = $this->punchRow($result['uid']);
        // El instante guardado y el que se hasheó son el mismo, con los mismos microsegundos.
        self::assertSame($row['occurred_at'], $result['occurred_at']);
        self::assertMatchesRegularExpression('/\.\d{6}Z$/', $result['occurred_at'], 'UTC con microsegundos');
    }

    public function testTheShiftDateIsTheDayOfTheSiteZone(): void
    {
        $pdo = $this->database->pdo();
        (new Staff($pdo))->createSite('KIR-01', 'Planta de Prueba Kiritimati', 'Pacific/Kiritimati');
        (new Staff($pdo))->createSite('MDW-01', 'Planta de Prueba Midway', 'Pacific/Midway');

        $east = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-este', 'KIR-01');
        $west = $this->fichaje()->registrar($this->actor(), 'salida', 'idem-oeste', 'MDW-01');

        $eastDay = $this->punchRow($east['uid'])['shift_date'];
        $westDay = $this->punchRow($west['uid'])['shift_date'];

        self::assertSame($this->dayInZone($east['occurred_at'], 'Pacific/Kiritimati'), $eastDay);
        self::assertSame($this->dayInZone($west['occurred_at'], 'Pacific/Midway'), $westDay);

        $apart = (new DateTimeImmutable($eastDay))->diff(new DateTimeImmutable($westDay))->days;
        self::assertContains($apart, [1, 2], 'las dos zonas están a 25 h: el día de trabajo no puede coincidir');
    }

    public function testACentreThatIsNotAvailableOrNotUniqueIsRejected(): void
    {
        $pdo = $this->database->pdo();

        $this->assertRejected('centro', fn () => $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-x', 'NO-EXISTE'));

        (new Staff($pdo))->createSite('GDL-02', 'Planta de Prueba Guadalajara', 'America/Mexico_City');
        // Dos centros activos y el formulario sin decir cuál: el centro entra en el hash,
        // así que no se puede adivinar.
        $this->assertRejected('centro', fn () => $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-y'));

        $chosen = $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-z', 'GDL-02');
        self::assertSame('GDL-02', $this->punchRow($chosen['uid'])['site_code']);
    }

    public function testAnInactiveSiteOrPersonCannotPunch(): void
    {
        $staff = new Staff($this->database->pdo());

        $staff->setSiteActive('MTY-01', false);
        $this->assertRejected('inactiva', fn () => $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-sitio', 'MTY-01'));

        $staff->setSiteActive('MTY-01', true);
        $staff->setWorkerActive('EMP-001', false);
        $this->assertRejected('inactiva', fn () => $this->fichaje()->registrar($this->actor(), 'entrada', 'idem-persona'));

        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'), 'un rechazo no deja marca');
    }

    public function testAnAccountWithoutPersonCannotPunch(): void
    {
        $actor = new Actor($this->newUid(), 'admin@ixaya.test', Role::Admin, null);

        $this->assertRejected('sinpersona', fn () => $this->fichaje()->registrar($actor, 'entrada', 'idem-admin'));
    }

    public function testAnUnknownTypeOrAMalformedIdemIsRejected(): void
    {
        try {
            $this->fichaje()->registrar($this->actor(), 'telepatia');
            self::fail('un tipo que no existe no puede escribir una marca');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('telepatia', $e->getMessage());
        }

        $this->assertRejected('idem', fn () => $this->fichaje()->registrar($this->actor(), 'entrada', "idem\nmalo"));

        self::assertSame(0, $this->countRows('SELECT count(*) FROM punch'), 'nada de esto escribió');
    }

    private function fichaje(): Fichaje
    {
        return new Fichaje($this->database->pdo());
    }

    private function actor(): Actor
    {
        return new Actor($this->newUid(), 'EMP-001', Role::Worker, 'EMP-001');
    }

    /** @param callable(): mixed $call */
    private function assertRejected(string $reason, callable $call): void
    {
        try {
            $call();
            self::fail('tenía que rechazarse con el motivo ' . $reason);
        } catch (FichajeRechazado $e) {
            self::assertSame($reason, $e->reason);
        }
    }

    /** @return array{uid: string, kind: string, origin: string, worker_code: string, site_code: string, shift_date: string, occurred_at: string, canonical: string, record_hash: string} */
    private function punchRow(string $uid): array
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT p.uid, p.kind, p.origin, to_char(p.shift_date, \'YYYY-MM-DD\') AS shift_date,
                    w.code AS worker_code, s.code AS site_code, p.canonical,
                    encode(p.record_hash, \'hex\') AS record_hash,
                    to_char(p.occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\') AS occurred_at
               FROM punch p
               JOIN worker w ON w.uid = p.worker_id
               JOIN site s ON s.uid = p.site_id
              WHERE p.uid = :uid'
        );
        $statement->execute([':uid' => $uid]);
        $row = $statement->fetch();
        self::assertIsArray($row, 'la marca tenía que existir en el libro');

        /** @var array{uid: string, kind: string, origin: string, worker_code: string, site_code: string, shift_date: string, occurred_at: string, canonical: string, record_hash: string} $row */
        return $row;
    }

    private function nowInDatabase(): DateTimeImmutable
    {
        $value = (string) $this->database->pdo()
            ->query('SELECT to_char(now() AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')')
            ->fetchColumn();

        return new DateTimeImmutable($value);
    }

    private function ago(string $interval): string
    {
        $statement = $this->database->pdo()->query(sprintf(
            'SELECT to_char(now() - interval \'%s\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')',
            $interval,
        ));

        return (string) $statement->fetchColumn();
    }

    /** El día de calendario de un instante en una zona, calculado aquí con la copia de PHP. */
    private function dayInZone(string $instant, string $zone): string
    {
        return (new DateTimeImmutable($instant))->setTimezone(new DateTimeZone($zone))->format('Y-m-d');
    }

    private function countRows(string $sql): int
    {
        return (int) $this->database->pdo()->query($sql)->fetchColumn();
    }
}
