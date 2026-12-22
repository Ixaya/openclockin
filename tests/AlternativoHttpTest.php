<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;

/**
 * `POST /api/alternativo`: la puerta por la que el terminal entrega lo que apuntó sin red.
 *
 * Lo que se prueba aquí es lo que no puede fallar en una entrega real: que sin token no entra
 * nada, que el mismo evento entregado dos veces no duplica y que la hora que viaja en el
 * cuerpo es la que queda en el libro.
 */
final class AlternativoHttpTest extends LedgerTestCase
{
    private const TOKEN = 'token-de-terminal-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        putenv('OPENCLOCKIN_TERMINAL_TOKEN=' . self::TOKEN);
    }

    protected function tearDown(): void
    {
        putenv('OPENCLOCKIN_TERMINAL_TOKEN');
        parent::tearDown();
    }

    public function testWithoutATokenTheRouteDoesNotExist(): void
    {
        $response = $this->app()->handle($this->peticion($this->cuerpo(1), self::TOKEN));

        self::assertSame(200, $response->status);
        self::assertSame(1, $this->respuesta($response)['aceptadas']);

        $sinConfigurar = new App($this->database->pdo());
        putenv('OPENCLOCKIN_TERMINAL_TOKEN');
        $response = $sinConfigurar->handle($this->peticion($this->cuerpo(1), self::TOKEN));

        self::assertSame(503, $response->status, 'sin token configurado no hay registro alternativo');
    }

    public function testAWrongTokenIsRejected(): void
    {
        $response = $this->app()->handle($this->peticion($this->cuerpo(1), 'otro-token'));

        self::assertSame(401, $response->status);
        self::assertSame(0, (int) $this->database->pdo()->query('SELECT count(*) FROM punch')->fetchColumn());
    }

    public function testTheSameEventDeliveredTwiceEntersOnceAndTheHourIsTheOneSent(): void
    {
        $cuerpo = $this->cuerpo(1);
        $primera = $this->respuesta($this->app()->handle($this->peticion($cuerpo, self::TOKEN)));
        $segunda = $this->respuesta($this->app()->handle($this->peticion($cuerpo, self::TOKEN)));

        self::assertSame(1, $primera['aceptadas']);
        self::assertSame(0, $primera['duplicadas']);
        self::assertSame(0, $segunda['aceptadas']);
        self::assertSame(1, $segunda['duplicadas']);
        self::assertSame('2026-12-14T15:00:00.000000Z', $primera['marcas'][0]['occurred_at']);

        self::assertSame(1, (int) $this->database->pdo()->query('SELECT count(*) FROM punch')->fetchColumn());
        self::assertSame(
            '2026-12-14T15:00:00.000000Z',
            (string) $this->database->pdo()
                ->query("SELECT to_char(occurred_at AT TIME ZONE 'UTC', 'YYYY-MM-DD\"T\"HH24:MI:SS.US\"Z\"') FROM punch")
                ->fetchColumn(),
            'la hora original que mandó el terminal es la que se guardó',
        );
    }

    public function testTheBodyMustCarryEvents(): void
    {
        $response = $this->app()->handle(new Request(
            'POST',
            '/api/alternativo',
            [],
            [],
            [],
            false,
            '{"eventos":[]}',
            ['authorization' => 'Bearer ' . self::TOKEN],
        ));

        self::assertSame(400, $response->status);
    }

    public function testTheRouteRefusesOtherMethods(): void
    {
        $response = $this->app()->handle(new Request('GET', '/api/alternativo'));

        self::assertSame(405, $response->status);
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    private function peticion(string $cuerpo, string $token): Request
    {
        return new Request(
            'POST',
            '/api/alternativo',
            [],
            [],
            [],
            false,
            $cuerpo,
            ['authorization' => 'Bearer ' . $token],
        );
    }

    private function cuerpo(int $cuantos): string
    {
        $eventos = [];
        for ($i = 0; $i < $cuantos; $i++) {
            $eventos[] = [
                'evento' => 'evento-http-' . $i,
                'persona' => 'EMP-001',
                'centro' => 'MTY-01',
                'tipo' => 'in',
                'hora' => '2026-12-14T15:00:00.000000Z',
                'canal' => 'kiosco',
                'dispositivo' => 'KIOSKO-1',
                'reloj_referencia' => '2026-12-14T14:00:00.000000Z',
                'desfase_segundos' => 600,
            ];
        }

        return json_encode(['eventos' => $eventos], JSON_THROW_ON_ERROR);
    }

    /** @return array<string, mixed> */
    private function respuesta(\OpenClockIn\Http\Response $response): array
    {
        return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
    }
}
