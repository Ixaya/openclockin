<?php

declare(strict_types=1);

namespace OpenClockIn\Tests;

use OpenClockIn\Http\App;
use OpenClockIn\Http\Request;
use OpenClockIn\Http\Response;
use OpenClockIn\Ledger;
use OpenClockIn\Seal\SealQueue;
use OpenClockIn\Session;
use OpenClockIn\Staff;

/**
 * `GET /api/estado` contra el contrato de la interfaz (`web/docs/API-CONTRACT.md`).
 *
 * La forma es la que consume la pantalla de fichaje, y aquí se comprueba que sale del libro
 * real: el reloj de PostgreSQL en la cabecera de **todas** las respuestas, `no-store`, el
 * turno abierto, la última marca, el periodo y la confirmación de una marca sólo para quien
 * la fichó.
 *
 * Sin datos de personas reales: EMP-001, EMP-002, MTY-01 y nombres de prueba.
 */
final class EstadoApiTest extends LedgerTestCase
{
    private const PASSWORD = 'clave-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();
        $this->database->seedAccount('EMP-001', self::PASSWORD, 'worker');
        $this->database->pdo()
            ->prepare('INSERT INTO worker (code, full_name) VALUES (:code, :name)')
            ->execute([':code' => 'EMP-002', ':name' => 'Segunda Persona de Prueba']);
        $this->database->seedAccount('EMP-002', self::PASSWORD, 'worker');
        $this->database->seedAdmin('admin@ixaya.test', self::PASSWORD);
    }

    public function testTheServerClockAndNoStoreTravelInEveryAnswer(): void
    {
        $answers = [
            'el estado' => $this->app()->handle(new Request('GET', '/api/estado')),
            'una redirección' => $this->app()->handle(new Request('GET', '/panel')),
            'un no encontrado' => $this->app()->handle(new Request('GET', '/no-existe')),
            'la salud' => $this->app()->handle(new Request('GET', '/salud')),
        ];

        foreach ($answers as $what => $response) {
            self::assertSame('no-store', $response->headers['Cache-Control'] ?? '', $what);
            self::assertMatchesRegularExpression(
                '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/',
                $response->headers['X-Hora-Del-Servidor'] ?? '',
                $what . ': la hora es el now() de PostgreSQL, en UTC y con microsegundos',
            );
        }
    }

    public function testAnAnonymousStateCarriesTheWholeContractAndTheFormToken(): void
    {
        $estado = $this->estado();

        self::assertSame(
            ['servidor', 'modo', 'cuenta', 'trabajador', 'centro', 'turno', 'ultima', 'acciones', 'formulario', 'confirmacion', 'sellado', 'periodo'],
            array_keys($estado),
            'el contrato no se amplía ni se recorta por gusto',
        );

        /** @var array<string, mixed> $servidor */
        $servidor = $estado['servidor'];
        self::assertSame(['ahoraUtc', 'zona', 'dia'], array_keys($servidor));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z$/', (string) $servidor['ahoraUtc']);
        self::assertSame('America/Mexico_City', (string) $servidor['zona'], 'sin centro resuelto se usa la zona de reserva');

        self::assertSame('web', $estado['modo']);
        self::assertNull($estado['cuenta'], 'sin sesión no hay cuenta, y eso no es lo mismo que una cuenta que no ficha');
        self::assertNull($estado['trabajador']);
        self::assertNull($estado['turno']);
        self::assertNull($estado['ultima']);
        self::assertNull($estado['centro']);
        self::assertNull($estado['confirmacion']);
        self::assertSame([], $estado['periodo']);
        self::assertSame(['activo' => false, 'enCola' => 0], $estado['sellado']);

        /** @var array<string, mixed> $acciones */
        $acciones = $estado['acciones'];
        self::assertNull($acciones['principal']);
        self::assertSame([], $acciones['secundarias']);

        // Sin identidad también viaja el formulario: el teclado del terminal necesita su
        // CSRF antes de saber quién es.
        /** @var array<string, mixed> $formulario */
        $formulario = $estado['formulario'];
        self::assertSame(['csrf', 'idem', 'destino'], array_keys($formulario));
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $formulario['csrf']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $formulario['idem']);
        self::assertSame('/fichar', $formulario['destino']);
    }

    public function testAnAdministratorSessionSaysItIsAnAccountThatDoesNotFingerprint(): void
    {
        // G10: la interfaz confundía «sin sesión» con «cuenta que no ficha» porque el estado
        // sólo traía `trabajador`. `cuenta` es lo que permite distinguirlas.
        $estado = $this->estado($this->login('admin@ixaya.test'));

        self::assertSame(['codigo' => 'admin@ixaya.test', 'rol' => 'admin'], $estado['cuenta']);
        self::assertNull($estado['trabajador'], 'una cuenta de administración no tiene persona a la que apuntar marcas');
    }

    public function testAWorkerStateCarriesTheirOwnAccountAndRole(): void
    {
        $estado = $this->estado($this->login('EMP-001'));

        self::assertSame(['codigo' => 'EMP-001', 'rol' => 'worker'], $estado['cuenta']);
        self::assertSame(['id' => 'EMP-001', 'nombre' => 'Trabajadora de Prueba'], $estado['trabajador']);
    }

    public function testAnIdentifiedWorkerGetsTheirTurnLastMarkAndPeriod(): void
    {
        $pdo = $this->database->pdo();
        $ledger = new Ledger($pdo);
        $start = $this->newUid();
        $ledger->appendPunch($this->punch($start, $this->ago('3 hours'), 'in'));
        $ledger->appendPunch($this->punch($this->newUid(), $this->ago('1 hour'), 'meal_start'));
        $ledger->appendPunch($this->punch($this->newUid(), $this->ago('40 minutes'), 'meal_end'));

        $estado = $this->estado($this->login('EMP-001'));

        self::assertSame(['id' => 'EMP-001', 'nombre' => 'Trabajadora de Prueba'], $estado['trabajador']);

        /** @var array<string, mixed> $turno */
        $turno = $estado['turno'];
        self::assertSame($this->occurredAt($start), $turno['inicioUtc'], 'el turno empieza en la última entrada sin corregir');
        self::assertFalse($turno['enComida']);
        self::assertFalse($turno['enPausa']);
        // 3 h hasta la comida, y desde la vuelta hasta ahora: lo de la comida no cuenta.
        self::assertEqualsWithDelta(9600, (int) $turno['trabajadoSeg'], 60);

        /** @var array<string, mixed> $ultima */
        $ultima = $estado['ultima'];
        self::assertSame('comida_fin', $ultima['tipo']);
        self::assertSame('fin de comida', $ultima['etiqueta']);
        self::assertSame('web', $ultima['origen']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $ultima['hash'], 'el hash del documento canónico v1');
        /** @var array<string, mixed> $sello */
        $sello = $ultima['sello'];
        self::assertSame(
            ['estado' => 'en_cola', 'folio' => null, 'politica' => null, 'selloUtc' => null, 'intentos' => 0],
            $sello,
            'sin PSC no hay sello: se dice «en cola», no «sellada»',
        );

        /** @var list<array<string, mixed>> $periodo */
        $periodo = $estado['periodo'];
        self::assertCount(3, $periodo);
        self::assertSame('comida_fin', $periodo[0]['tipo'], 'la más reciente primero');
        self::assertSame('entrada', $periodo[2]['tipo']);
        foreach ($periodo as $marca) {
            self::assertArrayHasKey('autor', $marca);
            self::assertArrayHasKey('motivo', $marca);
            self::assertNull($marca['corrigeA'], 'ninguna de estas marcas corrige a otra');
        }

        /** @var array<string, mixed> $acciones */
        $acciones = $estado['acciones'];
        /** @var array<string, mixed> $principal */
        $principal = $acciones['principal'];
        self::assertSame('salida', $principal['tipo']);
        self::assertTrue($principal['principal']);
        /** @var list<array<string, mixed>> $secundarias */
        $secundarias = $acciones['secundarias'];
        self::assertSame(['comida_inicio', 'pausa_inicio'], array_column($secundarias, 'tipo'));

        /** @var array<string, mixed> $sellado */
        $sellado = $estado['sellado'];
        self::assertFalse($sellado['activo'], 'sin OPENCLOCKIN_PSC_URL no hay PSC contratado: no se dice que sí');
        self::assertSame(3, $sellado['enCola']);
    }

    public function testWithAPscConfiguredTheStateSaysSealingIsOn(): void
    {
        $ledger = new Ledger($this->database->pdo());
        $ledger->appendPunch($this->punch($this->newUid(), $this->ago('5 minutes'), 'in'));

        $previous = getenv('OPENCLOCKIN_PSC_URL');
        putenv('OPENCLOCKIN_PSC_URL=https://psc.example/tst');

        try {
            /** @var array<string, mixed> $sellado */
            $sellado = $this->estado($this->login('EMP-001'))['sellado'];
            self::assertTrue($sellado['activo'], 'hay PSC configurado y la pantalla lo puede decir');
            self::assertSame(1, $sellado['enCola'], 'pero la marca todavía no tiene sello');
        } finally {
            putenv($previous === false ? 'OPENCLOCKIN_PSC_URL' : 'OPENCLOCKIN_PSC_URL=' . $previous);
        }
    }

    /**
     * `sello.intentos` no es un cero de adorno: es lo que la cola lleva gastado en esa marca,
     * y es lo que explica «en cola» cuando el PSC lleva un rato sin contestar.
     */
    public function testTheQueueAttemptsAreVisibleForAMarkThatIsNotSealedYet(): void
    {
        $uid = $this->newUid();
        (new Ledger($this->database->pdo()))->appendPunch($this->punch($uid, $this->ago('5 minutes'), 'in'));

        $queue = new SealQueue($this->database->pdo());
        $job = $queue->claim(1)[0];
        $queue->markFailed($job['uid'], $job['attempts'], 'el PSC no contesta');

        $estado = $this->estado($this->login('EMP-001'));
        /** @var list<array<string, mixed>> $periodo */
        $periodo = $estado['periodo'];

        self::assertSame(1, $periodo[0]['sello']['intentos']);
        self::assertSame('en_cola', $periodo[0]['sello']['estado'], 'un intento fallido no es un sello');
    }

    public function testTheConfirmationIsOnlyForTheMarkTheWorkerOwns(): void
    {
        $ledger = new Ledger($this->database->pdo());
        $own = $this->newUid();
        $other = $this->newUid();
        $ledger->appendPunch($this->punch($own, $this->ago('10 minutes'), 'in'));
        $ledger->appendPunch($this->punch($other, $this->ago('9 minutes'), 'in', workerCode: 'EMP-002'));

        $cookie = $this->login('EMP-001');

        $mine = $this->estado($cookie, ['marca' => $own]);
        /** @var array<string, mixed> $confirmacion */
        $confirmacion = $mine['confirmacion'];
        self::assertSame($own, $confirmacion['marca']['id']);
        self::assertFalse($confirmacion['duplicada']);

        $repeated = $this->estado($cookie, ['marca' => $own, 'duplicada' => '1']);
        /** @var array<string, mixed> $repeatedConfirmacion */
        $repeatedConfirmacion = $repeated['confirmacion'];
        self::assertTrue($repeatedConfirmacion['duplicada'], 'el 303 de un envío repetido se pinta igual');

        $foreign = $this->estado($cookie, ['marca' => $other]);
        self::assertNull($foreign['confirmacion'], 'la marca de otra persona no se confirma ni se insinúa');

        /** @var list<array<string, mixed>> $periodo */
        $periodo = $foreign['periodo'];
        self::assertCount(1, $periodo, 'el periodo es sólo de quien está identificado');
        self::assertSame($own, $periodo[0]['id']);
    }

    public function testTheIdentifiedWorkerSeesTheCentreTheirMarkWouldLandIn(): void
    {
        $estado = $this->estado($this->login('EMP-001'));

        self::assertSame(
            ['id' => 'MTY-01', 'nombre' => 'Planta Monterrey', 'token' => 'MTY-01'],
            $estado['centro'],
            'con un solo centro activo, es el que recibiría la marca',
        );

        /** @var array<string, mixed> $servidor */
        $servidor = $estado['servidor'];
        self::assertSame('America/Monterrey', $servidor['zona'], 'y el día de trabajo es el suyo');
        self::assertSame($this->dayInSiteZone(), $servidor['dia']);
    }

    public function testWithSeveralActiveSitesTheStateDoesNotInventOne(): void
    {
        (new Staff($this->database->pdo()))->createSite('GDL-02', 'Planta de Prueba Guadalajara', 'America/Mexico_City');

        $estado = $this->estado($this->login('EMP-001'));

        self::assertNull($estado['centro'], 'con dos centros activos no se elige por nadie');
        /** @var array<string, mixed> $servidor */
        $servidor = $estado['servidor'];
        self::assertSame('America/Mexico_City', $servidor['zona'], 'se vuelve a la zona de reserva');
    }

    public function testTheCentreOfTheTerminalLinkResolvesByItsCode(): void
    {
        $estado = $this->estado(null, ['centro' => 'MTY-01']);

        self::assertSame(
            ['id' => 'MTY-01', 'nombre' => 'Planta Monterrey', 'token' => 'MTY-01'],
            $estado['centro'],
        );

        /** @var array<string, mixed> $servidor */
        $servidor = $estado['servidor'];
        self::assertSame('America/Monterrey', $servidor['zona'], 'la zona del centro manda sobre la de reserva');
        self::assertSame($this->dayInSiteZone(), $servidor['dia'], 'el día es el del calendario del centro');
    }

    public function testAnUnknownCentreIsSimplyNotResolved(): void
    {
        $estado = $this->estado(null, ['centro' => 'NO-EXISTE']);

        self::assertNull($estado['centro']);
        /** @var array<string, mixed> $servidor */
        $servidor = $estado['servidor'];
        self::assertSame('America/Mexico_City', $servidor['zona']);
    }

    private function app(): App
    {
        return new App($this->database->pdo());
    }

    /**
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    private function estado(?string $cookie = null, array $query = []): array
    {
        $cookies = $cookie === null ? [] : ['oci_sesion' => $cookie];
        $response = $this->app()->handle(new Request('GET', '/api/estado', $query, [], $cookies));

        self::assertSame(200, $response->status, 'cuerpo: ' . $response->body);
        self::assertStringStartsWith('application/json', $response->headers['Content-Type'] ?? '');

        /** @var array<string, mixed> $data */
        $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $data;
    }

    private function login(string $code): string
    {
        $form = $this->app()->handle(new Request('GET', '/entrar'));
        $header = $form->headers['Set-Cookie'] ?? '';
        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $header, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'la sesión anónima tenía que emitir cookie');

        return $this->loginWith($matches[1], $code, $form->body);
    }

    private function loginWith(string $cookie, string $code, string $html): string
    {
        preg_match('/name="_csrf" value="([0-9a-f]{64})"/', $html, $matches);
        self::assertNotEmpty($matches[1] ?? '', 'el formulario de entrada tiene que traer su CSRF');

        $response = $this->app()->handle(new Request('POST', '/entrar', [], [
            '_csrf' => $matches[1],
            'codigo' => $code,
            'contrasena' => self::PASSWORD,
        ], ['oci_sesion' => $cookie]));
        self::assertSame('/panel', $response->headers['Location'], 'la prueba necesita sesión abierta');

        preg_match('/' . Session::COOKIE_NAME . '=([0-9a-f]{64})/', $response->headers['Set-Cookie'] ?? '', $after);
        self::assertNotEmpty($after[1] ?? '', 'al entrar se estrena cookie');

        return $after[1];
    }

    private function ago(string $interval): string
    {
        $statement = $this->database->pdo()->query(sprintf(
            'SELECT to_char(now() - interval \'%s\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')',
            $interval,
        ));

        return (string) $statement->fetchColumn();
    }

    /** El instante canónico tal como quedó guardado, leído del libro. */
    private function occurredAt(string $uid): string
    {
        $statement = $this->database->pdo()->prepare(
            'SELECT to_char(occurred_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')
               FROM punch WHERE uid = :uid'
        );
        $statement->execute([':uid' => $uid]);

        return (string) $statement->fetchColumn();
    }

    private function dayInSiteZone(): string
    {
        return (string) $this->database->pdo()->query(
            'SELECT to_char((now() AT TIME ZONE s.timezone)::date, \'YYYY-MM-DD\') FROM site s WHERE s.code = \'MTY-01\''
        )->fetchColumn();
    }
}
