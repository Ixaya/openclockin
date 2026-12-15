<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Actor;
use OpenClockIn\Role;
use OpenClockIn\Session;

/**
 * Sesión y CSRF: la cookie guarda un token que la base no conoce en claro, entrar estrena
 * token (fin de la fijación de sesión) y salir borra la fila.
 */
final class SessionTest extends LedgerTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001');
    }

    public function testASessionWithoutCookieIsAnonymousAndGetsAFreshToken(): void
    {
        $session = Session::open($this->database->pdo(), null);

        self::assertNull($session->accountUid());
        self::assertTrue($session->needsCookie());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session->cookieValue());
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $session->csrfToken());
    }

    public function testTheDatabaseNeverHoldsTheCookieValue(): void
    {
        $session = Session::open($this->database->pdo(), null);

        $statement = $this->database->pdo()->query('SELECT encode(token_hash, \'hex\') FROM session');
        $stored = (string) $statement->fetchColumn();

        self::assertNotSame($session->cookieValue(), $stored);
        self::assertSame(hash('sha256', $session->cookieValue()), $stored, 'la base guarda el SHA-256 del token');
    }

    public function testTheCookieReopensTheSameSessionWithoutEmittingAnother(): void
    {
        $first = Session::open($this->database->pdo(), null);
        $second = Session::open($this->database->pdo(), $first->cookieValue());

        self::assertSame($first->csrfToken(), $second->csrfToken());
        self::assertFalse($second->needsCookie());
    }

    public function testAnExpiredSessionIsNotReused(): void
    {
        $first = Session::open($this->database->pdo(), null);
        $this->database->pdo()->exec("UPDATE session SET expires_at = now() - interval '1 second'");

        $second = Session::open($this->database->pdo(), $first->cookieValue());

        self::assertNotSame($first->csrfToken(), $second->csrfToken());
        self::assertTrue($second->needsCookie());
    }

    public function testCsrfOnlyAcceptsTheExactToken(): void
    {
        $session = Session::open($this->database->pdo(), null);

        self::assertTrue($session->csrfIsValid($session->csrfToken()));
        self::assertFalse($session->csrfIsValid(substr($session->csrfToken(), 0, 32)));
        self::assertFalse($session->csrfIsValid(''));
    }

    public function testLoggingInRotatesTheTokenAndTheCsrfSoTheOldCookieIsDead(): void
    {
        $pdo = $this->database->pdo();
        $session = Session::open($pdo, null);
        $oldCookie = $session->cookieValue();
        $oldCsrf = $session->csrfToken();
        $accountUid = (string) $pdo->query("SELECT uid FROM account WHERE code = 'EMP-001'")->fetchColumn();

        $session->login(new Actor($accountUid, 'EMP-001', Role::Worker, 'EMP-001'));

        self::assertNotSame($oldCookie, $session->cookieValue());
        self::assertNotSame($oldCsrf, $session->csrfToken());
        self::assertSame($accountUid, $session->accountUid());
        self::assertTrue($session->needsCookie(), 'hay que emitir la cookie nueva');

        $reopened = Session::open($pdo, $oldCookie);
        self::assertNull($reopened->accountUid(), 'la cookie anterior ya no abre la sesión');
    }

    public function testCreatingASessionPrunesTheExpiredOnes(): void
    {
        $pdo = $this->database->pdo();
        $old = Session::open($pdo, null);
        self::assertNotSame('', $old->cookieValue());

        $pdo->exec("UPDATE session SET expires_at = now() - interval '1 hour'");
        Session::open($pdo, null);

        self::assertSame(1, (int) $pdo->query('SELECT count(*) FROM session')->fetchColumn(), 'la caducada se tira al abrir otra');
    }

    public function testLoggingOutDeletesTheRow(): void
    {
        $pdo = $this->database->pdo();
        $session = Session::open($pdo, null);
        $cookie = $session->cookieValue();

        $session->logout();

        self::assertFalse($session->needsCookie());
        self::assertSame(0, (int) $pdo->query('SELECT count(*) FROM session')->fetchColumn());
        self::assertNull(Session::open($pdo, $cookie)->accountUid());
    }
}
