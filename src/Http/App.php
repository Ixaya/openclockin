<?php

declare(strict_types=1);

namespace OpenClockIn\Http;

use InvalidArgumentException;
use JsonException;
use OpenClockIn\AccessDenied;
use OpenClockIn\Alternativa;
use OpenClockIn\Anchor\AnchorStore;
use OpenClockIn\Actor;
use OpenClockIn\Auth;
use OpenClockIn\Correccion;
use OpenClockIn\CorreccionRechazada;
use OpenClockIn\Estado;
use OpenClockIn\Fichaje;
use OpenClockIn\FichajeRechazado;
use OpenClockIn\Informe;
use OpenClockIn\Instant;
use OpenClockIn\Ledger;
use OpenClockIn\LoginRejected;
use OpenClockIn\PunchReader;
use OpenClockIn\RegistroJornada;
use OpenClockIn\Role;
use OpenClockIn\Seal\ProviderRefused;
use OpenClockIn\Seal\ProviderRegistry;
use OpenClockIn\Seal\SealingProvider;
use OpenClockIn\Seal\SealQueue;
use OpenClockIn\Session;
use OpenClockIn\Staff;
use OpenClockIn\TipoMarca;
use OpenClockIn\Uuid;
use PDO;
use PDOException;
use Throwable;

/**
 * Enrutador y manejadores de la v1: sesión, entrada y salida, alta de personas y centros.
 *
 * Es un `match` explícito y no un framework: hay nueve rutas y añadir una debería costar
 * una línea, no una dependencia. Todo lo que es regla de negocio (quién soy, qué puedo
 * leer, cómo se guarda una contraseña) vive en `src/`, fuera de aquí.
 *
 * La hora que se publica en `X-Hora-Del-Servidor` y la que decidirá la hora de una marca
 * salen del mismo `now()` de PostgreSQL: el reloj del proceso web no la pone.
 */
final class App
{
    private ?string $serverInstant = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function handle(Request $request): Response
    {
        try {
            $response = $this->route($request);
        } catch (AccessDenied $e) {
            $response = Response::html(Views::message('Sin permiso', $e->getMessage()), 403);
        } catch (Throwable $e) {
            // Al log, nunca al navegador: el mensaje puede llevar datos de una persona.
            error_log('openclockin: ' . $e->getMessage());
            $response = Response::html(Views::message('Error', 'No se pudo completar la operación.'), 500);
        }

        return $response
            ->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Hora-Del-Servidor', $this->serverInstant());
    }

    private function route(Request $request): Response
    {
        $path = $request->path;
        $method = $request->method;

        if ($path === '/salud') {
            return $this->health();
        }

        $session = Session::open($this->pdo, $request->cookie(Session::COOKIE_NAME));

        $workerAction = [];
        $siteAction = [];
        $passwordAction = [];
        $receiptAction = [];
        $workerMatch = $method === 'POST'
            && preg_match('#^/admin/trabajadores/([^/]+)/(activar|desactivar)$#', $path, $workerAction) === 1;
        $siteMatch = $method === 'POST'
            && preg_match('#^/admin/centros/([^/]+)/(activar|desactivar)$#', $path, $siteAction) === 1;
        $passwordMatch = $method === 'POST'
            && preg_match('#^/admin/trabajadores/([^/]+)/clave$#', $path, $passwordAction) === 1;
        $receiptMatch = $method === 'GET'
            && preg_match('#^/recibos/([^/]+)$#', $path, $receiptAction) === 1;

        $response = match (true) {
            $path === '/entrar' && $method === 'POST' => $this->login($request, $session),
            $path === '/entrar' => $this->loginForm($request, $session),
            $path === '/salir' && $method === 'POST' => $this->logout($request, $session),
            $path === '/informe' && $method === 'GET' => $this->informe($request, $session),
            $path === '/informe.csv' && $method === 'GET' => $this->informeCsv($request, $session),
            $path === '/fichar' && $method === 'POST' => $this->fichar($request, $session),
            $path === '/fichar' => $this->ficharForm($request, $session),
            $path === '/api/estado' && $method === 'GET' => $this->estado($request, $session),
            $path === '/api/alternativos' && $method === 'POST' => $this->alternativos($request),
            $path === '/registro.csv' && $method === 'GET' => $this->registro($request, $session, true),
            $path === '/registro.json' && $method === 'GET' => $this->registro($request, $session, false),
            $path === '/corregir-marca' && $method === 'POST' => $this->corregirMarca($request, $session),
            $path === '/corregir-marca' => $this->correcciones($request, $session),
            $path === '/', $path === '/panel' => $this->panel($session),
            $path === '/marcas' => $this->punches($request, $session),
            $path === '/admin/trabajadores' && $method === 'POST' => $this->createWorker($request, $session),
            $path === '/admin/trabajadores' => $this->workers($request, $session),
            $path === '/admin/centros' && $method === 'POST' => $this->createSite($request, $session),
            $path === '/admin/centros' => $this->sites($request, $session),
            $workerMatch => $this->toggleWorker($request, $session, rawurldecode($workerAction[1]), $workerAction[2] === 'activar'),
            $siteMatch => $this->toggleSite($request, $session, rawurldecode($siteAction[1]), $siteAction[2] === 'activar'),
            $passwordMatch => $this->resetPassword($request, $session, rawurldecode($passwordAction[1])),
            $receiptMatch => $this->receipt($session, rawurldecode($receiptAction[1])),
            $path === '/admin/anclaje' && $method === 'POST' => $this->activateAnchor($request, $session),
            $path === '/admin/anclaje' => $this->anchorsScreen($request, $session),
            $path === '/admin/alternativas' && $method === 'GET' => $this->alternativasScreen($session),
            $path === '/salir' || $path === '/api/estado' || $path === '/informe' || $path === '/informe.csv'
                || $path === '/api/alternativos' || $path === '/registro.csv' || $path === '/registro.json'
                || str_starts_with($path, '/admin/') || str_starts_with($path, '/recibos/') => Response::html(
                Views::message('Método no permitido', 'Esa dirección no acepta ese método.'),
                405,
            ),
            default => Response::html(Views::message('No encontrado', 'Esa dirección no existe.'), 404),
        };

        if ($session->needsCookie()) {
            $response = $response->withHeader(
                'Set-Cookie',
                self::sessionCookie($session->cookieValue(), $request->secure),
            );
        }

        return $response;
    }

    /**
     * `/salud`: lo que un operador necesita saber sin entrar al producto.
     *
     * Tres cosas del sellado, y ninguna cuesta más que un agregado:
     *  · **quién firma** (el proveedor activo del registro, o «entorno» si la instalación
     *    viene de la v1 y sigue con `OPENCLOCKIN_PSC_URL`);
     *  · **si hay cola pendiente**, que es lo que crece cuando el PSC no contesta;
     *  · **cuándo fue el último sello bueno**, que es lo que envejece cuando nadie mira.
     *
     * Si la base no está migrada o el registro falla, el healthcheck **no** se cae: dice
     * `ok: true` con el diagnóstico en `null` y el motivo en `error` — un 503 aquí tumbaría
     * la instalación por un problema de diagnóstico, y lo que hay que ver es justo el
     * diagnóstico.
     */
    private function health(): Response
    {
        $sealing = ['provider' => null, 'queue' => null, 'source' => 'environment', 'error' => null];

        try {
            $registry = ProviderRegistry::fromEnvironment($this->pdo);
            $row = $registry->activeRow();
            if ($row !== null) {
                $sealing['source'] = 'registry';
                $sealing['provider'] = [
                    'code' => (string) $row['code'],
                    'name' => (string) $row['name'],
                    'environment' => (string) $row['environment'],
                    'policy_oid' => $row['policy_oid'],
                    'has_ca_chain' => $row['has_ca_chain'] === true,
                    'active' => true,
                ];
            }

            $sealing['queue'] = (new SealQueue($this->pdo))->summary();

            // Los anclajes públicos van aparte del sello a propósito: no son constancias y no se
            // suman a la cuenta de «selladas». Un pendiente de bloque es normal, no un fallo.
            $sealing['anchors'] = (new AnchorStore($this->pdo))->summary();
            $sealing['anchor_providers'] = array_values(array_map(
                static fn (SealingProvider $witness): array => [
                    'code' => $witness->code(),
                    'kind' => $witness->kind(),
                    'level' => $witness->level(),
                ],
                array_filter($registry->witnesses(), static fn (SealingProvider $witness): bool => $witness->kind() !== SealingProvider::KIND_RFC3161),
            ));
        } catch (Throwable $e) {
            $sealing['error'] = $e->getMessage();
        }

        return Response::json([
            'ok' => true,
            'ahora_utc' => $this->serverInstant(),
            'php' => PHP_VERSION,
            'sellado' => $sealing,
        ]);
    }

    private function loginForm(Request $request, Session $session): Response
    {
        if ($this->actor($session) !== null) {
            return Response::redirect('/panel');
        }

        return Response::html(Views::login(
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    private function login(Request $request, Session $session): Response
    {
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/entrar?error=csrf');
        }

        try {
            $actor = (new Auth($this->pdo))->authenticate($request->post('codigo'), $request->post('contrasena'));
        } catch (LoginRejected $e) {
            return Response::redirect('/entrar?error=' . $e->reason);
        }

        $session->login($actor);

        return Response::redirect('/panel');
    }

    private function logout(Request $request, Session $session): Response
    {
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/panel?error=csrf');
        }

        $session->logout();

        return Response::redirect('/entrar')->withHeader('Set-Cookie', self::clearedCookie($request->secure));
    }

    /**
     * El formulario de fichaje. Es el camino que funciona sin JavaScript: el navegador
     * envía el formulario, aquí se escribe en el libro y se contesta con un `303` a la
     * confirmación, para que un F5 no mande el envío otra vez.
     */
    private function fichar(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::redirect('/entrar?motivo=sesion');
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/fichar?error=csrf');
        }
        if (TipoMarca::kindOf(trim($request->post('tipo'))) === null) {
            return Response::redirect('/fichar?error=tipo');
        }

        try {
            $result = (new Fichaje($this->pdo))->registrar(
                $actor,
                $request->post('tipo'),
                $request->post('_idem'),
                $request->post('centro'),
            );
        } catch (FichajeRechazado $e) {
            return Response::redirect('/fichar?error=' . $e->reason);
        }

        return Response::redirect(
            '/fichar?marca=' . rawurlencode($result['uid']) . ($result['duplicada'] ? '&duplicada=1' : '')
        );
    }

    /**
     * Página de fichaje que sirve PHP cuando el formulario no viene de la interfaz Nuxt.
     * La interfaz de producto es Nuxt y habla con `/api/estado`; esto es la misma cosa sin
     * JavaScript, para que una instalación sin Node se pueda usar.
     */
    private function ficharForm(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::redirect('/entrar?motivo=sesion');
        }

        $estado = (new Estado($this->pdo))->build(
            $actor,
            $session->csrfToken(),
            $request->query('centro'),
            $request->query('marca'),
            $request->query('duplicada') === '1',
        );

        return Response::html(Views::fichar($actor, $estado, $session->csrfToken(), $request->query('error')));
    }

    /**
     * Todo lo que pinta una pantalla, en una petición: el contrato es el de
     * `web/docs/API-CONTRACT.md`. La hora del servidor viaja además en la cabecera de
     * todas las respuestas, no sólo en el cuerpo de esta.
     */
    private function estado(Request $request, Session $session): Response
    {
        return Response::json((new Estado($this->pdo))->build(
            $this->actor($session),
            $session->csrfToken(),
            $request->query('centro'),
            $request->query('marca'),
            $request->query('duplicada') === '1',
        ));
    }

    /**
     * `POST /api/alternativos`: el kiosko entrega lo que capturó sin red.
     *
     * Tres puertas, y ninguna es opcional: el token del terminal dice **quién** puede
     * entregar; la firma HMAC por evento dice **que el contenido no se tocó**; y la
     * idempotencia por `event_uid` dice que un reenvío no crea otra marca. El endpoint no
     * inventa la hora: incorpora la que el terminal declara y anota su desvío.
     */
    private function alternativos(Request $request): Response
    {
        $token = trim((string) (getenv('OPENCLOCKIN_ALTERNATIVE_TOKEN') ?: ''));
        if ($token === '') {
            return Response::json([
                'error' => 'sin_configurar',
                'detalle' => 'Falta OPENCLOCKIN_ALTERNATIVE_TOKEN: el endpoint de registro alternativo está apagado.',
            ], 503);
        }
        if (! hash_equals($token, $request->header('x-terminal-token'))) {
            return Response::json(['error' => 'no_autorizado', 'detalle' => 'Token de terminal ausente o incorrecto.'], 401);
        }
        if (! Alternativa::configurada()) {
            return Response::json([
                'error' => 'sin_clave',
                'detalle' => 'Falta OPENCLOCKIN_ALTERNATIVE_KEY: sin clave no se puede comprobar la firma.',
            ], 503);
        }
        if (trim($request->body) === '') {
            return Response::json(['error' => 'cuerpo_vacio', 'detalle' => 'Se esperaba un JSON con «eventos».'], 400);
        }

        try {
            $payload = json_decode($request->body, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            return Response::json(['error' => 'json_invalido', 'detalle' => 'El cuerpo no es JSON: ' . $e->getMessage()], 400);
        }

        if (! is_array($payload) || ! is_array($payload['eventos'] ?? null)) {
            return Response::json(['error' => 'forma_invalida', 'detalle' => 'Se esperaba {"eventos": [...]}.'], 400);
        }

        try {
            $resultado = (new Alternativa($this->pdo))->incorporar(
                array_values($payload['eventos']),
                Alternativa::SOURCE_KIOSK,
            );
        } catch (InvalidArgumentException $e) {
            return Response::json(['error' => 'lote_invalido', 'detalle' => $e->getMessage()], 400);
        }

        return Response::json($resultado + ['ahora_utc' => $this->serverInstant()]);
    }

    /**
     * `GET /admin/alternativas`: la bandeja visible. Una marca alterna se distingue de una
     * en línea y se ve su desvío; si quedara algo pendiente por una incidencia, sale arriba.
     */
    private function alternativasScreen(Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        $alternativa = new Alternativa($this->pdo);

        return Response::html(Views::alternativas(
            $actor,
            $alternativa->listado(200),
            $alternativa->resumen(),
            $session->csrfToken(),
        ));
    }

    /**
     * `GET /registro.json` y `GET /registro.csv`: el documento de la Disposición Cuarta.
     *
     * El JSON se sirve en forma canónica y como descarga, para que su SHA-256 se pueda
     * recalcular fuera; el CSV es el mismo documento en el formato declarado. Los dos dicen
     * qué registros fueron alternativos y con qué desvío de reloj.
     */
    private function registro(Request $request, Session $session, bool $csv): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        try {
            $periodo = (new Informe($this->pdo))->periodo(
                $request->query('periodo'),
                $request->query('desde'),
                $request->query('hasta'),
                $request->query('centro'),
            );
            $documento = (new RegistroJornada($this->pdo))->documento(
                $actor,
                $periodo,
                $request->query('centro'),
                $request->query('trabajador'),
            );
        } catch (InvalidArgumentException $e) {
            return Response::html(Views::message('Registro de jornada', $e->getMessage()), 400);
        }

        $nombre = sprintf('registro-%s_%s', (string) $documento['periodo']['desde'], (string) $documento['periodo']['hasta']);

        return $csv
            ? Response::csv(RegistroJornada::csv($documento), $nombre . '.csv')
            : Response::jsonDownload(
                (string) json_encode($documento, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                $nombre . '.json',
            );
    }

    private function panel(Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::redirect('/entrar?motivo=sesion');
        }

        $punches = $actor->workerCode === null
            ? []
            : (new PunchReader($this->pdo))->recent($actor, null, 10);

        return Response::html(Views::panel($actor, $punches, $session->csrfToken()));
    }

    private function punches(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::redirect('/entrar?motivo=sesion');
        }

        $pedido = trim($request->query('worker_code'));
        $code = $pedido !== '' ? $pedido : (string) ($actor->workerCode ?? '');

        // Una cuenta de administración no está enlazada a una persona que fiche: sin código
        // pedido no hay marcas que listar, y eso no es un error. La página pide de quién,
        // igual que `/corregir-marca`; devolver 400 aquí rompía el enlace «Marcas» del menú.
        $punches = [];
        if ($code !== '') {
            try {
                $punches = (new PunchReader($this->pdo))->recent($actor, $code, 200);
            } catch (InvalidArgumentException $e) {
                return Response::html(Views::message('Sin marcas que mostrar', $e->getMessage()), 400);
            }
        }

        return Response::html(Views::punches(
            $actor,
            $punches,
            $code,
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    /**
     * El informe del periodo, en pantalla.
     *
     * Es una consulta: no cambia nada y no necesita `_csrf` (el `_csrf` protege lo que
     * escribe). Lo que sí exige es sesión, y el alcance lo decide el dominio: un trabajador
     * sólo ve sus horas y pedir otro código es un 403.
     */
    private function informe(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        try {
            $informe = $this->informeDelPeriodo($actor, $request);
        } catch (InvalidArgumentException $e) {
            return Response::html(Views::message('Informe de horas', $e->getMessage()), 400);
        }

        return Response::html(Views::informe(
            $actor,
            $informe,
            (new Staff($this->pdo))->sites(),
            $session->csrfToken(),
            $request->query('centro'),
            $request->query('trabajador'),
        ));
    }

    /**
     * Pantalla de corrección: buscar persona y día, ver las marcas y corregir una.
     *
     * Es la única puerta de escritura sobre marcas que ya existen, y no escribe sobre
     * ellas: manda a `Correccion`, que añade una marca y su fila de corrección. No hay
     * aquí ningún camino para editar ni borrar, y la base tampoco lo aceptaría.
     */
    private function correcciones(Request $request, Session $session): Response
    {
        $actor = $this->requireCorrector($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        $code = trim($request->query('worker_code'));
        $dia = trim($request->query('dia'));

        if ($code === '') {
            return Response::html(Views::correcciones(
                $actor,
                [],
                '',
                '',
                $session->csrfToken(),
                $request->query('error'),
                $request->query('motivo'),
            ));
        }

        if ($dia === '') {
            // El día que se abre por defecto es el último con marcas de esa persona: no se
            // adivina en qué zona horaria está mirando quien corrige.
            $dia = (new PunchReader($this->pdo))->lastDay($actor, $code)
                ?? Instant::serverClock($this->pdo)['day'];
        }

        if (! self::isCalendarDay($dia)) {
            return Response::html(Views::correcciones(
                $actor,
                [],
                $code,
                '',
                $session->csrfToken(),
                'dia',
                '',
            ));
        }

        return Response::html(Views::correcciones(
            $actor,
            (new PunchReader($this->pdo))->forDay($actor, $code, $dia),
            $code,
            $dia,
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    /**
     * El mismo informe, en CSV. Las cabeceras de formato (separador `;`, decimales con coma)
     * están declaradas en `docs/HTTP-API.md` y en la propia pantalla.
     */
    private function informeCsv(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        try {
            $informe = $this->informeDelPeriodo($actor, $request);
        } catch (InvalidArgumentException $e) {
            return Response::html(Views::message('Informe de horas', $e->getMessage()), 400);
        }

        $periodo = is_array($informe['periodo'] ?? null) ? $informe['periodo'] : [];

        return Response::csv(
            Informe::csv($informe),
            sprintf('informe-%s_%s.csv', (string) ($periodo['desde'] ?? ''), (string) ($periodo['hasta'] ?? '')),
        );
    }

    /** @return array<string, mixed> */
    private function informeDelPeriodo(Actor $actor, Request $request): array
    {
        $informe = new Informe($this->pdo);
        $periodo = $informe->periodo(
            $request->query('periodo'),
            $request->query('desde'),
            $request->query('hasta'),
            $request->query('centro'),
        );

        return $informe->build($actor, $periodo, $request->query('centro'), $request->query('trabajador'));
    }

    /**
     * `POST /corregir-marca`: la marca corregida se escribe con `Ledger::correctPunch()`.
     *
     * El autor sale de la sesión; si el formulario manda un nombre, se ignora (lo fija
     * `CorreccionHttpTest`). Un motivo vacío no llega al libro: contesta `?error=motivo`.
     */
    private function corregirMarca(Request $request, Session $session): Response
    {
        $actor = $this->requireCorrector($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect(self::backToTheScreen($request, 'csrf'));
        }

        try {
            $result = (new Correccion($this->pdo))->corregir(
                $actor,
                $request->post('marca'),
                $request->post('tipo'),
                $request->post('hora'),
                $request->post('motivo'),
            );
        } catch (CorreccionRechazada $e) {
            return Response::redirect(self::backToTheScreen($request, $e->reason));
        }

        return Response::redirect(
            self::backToTheScreen($request, 'corregida') . '&marca=' . rawurlencode($result['uid'])
        );
    }

    /** Volver a la misma búsqueda, con el aviso: un F5 no repite la corrección. */
    private static function backToTheScreen(Request $request, string $error): string
    {
        $query = ['error' => $error];
        $code = trim($request->post('worker_code'));
        $dia = trim($request->post('dia'));
        if ($code !== '') {
            $query['worker_code'] = $code;
        }
        if ($dia !== '') {
            $query['dia'] = $dia;
        }

        return '/corregir-marca?' . http_build_query($query);
    }

    private static function isCalendarDay(string $value): bool
    {
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $parsed instanceof \DateTimeImmutable && $parsed->format('Y-m-d') === $value;
    }

    private function workers(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        return Response::html(Views::workers(
            $actor,
            (new Staff($this->pdo))->workers(),
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    private function sites(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        return Response::html(Views::sites(
            $actor,
            (new Staff($this->pdo))->sites(),
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    private function createWorker(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/trabajadores?error=csrf');
        }

        try {
            (new Staff($this->pdo))->createWorker(
                $request->post('codigo'),
                $request->post('nombre'),
                $request->post('acceso'),
                Role::parse($request->post('rol', 'worker')),
                $request->post('contrasena'),
                $request->post('pin'),
            );
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/admin/trabajadores?error=datos&motivo=' . rawurlencode($e->getMessage()));
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') {
                return Response::redirect('/admin/trabajadores?error=existe');
            }
            throw $e;
        }

        return Response::redirect('/admin/trabajadores?error=alta');
    }

    /**
     * `GET /admin/anclaje`: la pantalla del anclaje público, con la advertencia y la confirmación.
     */
    private function anchorsScreen(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        return Response::html(Views::anchors(
            $actor,
            ProviderRegistry::fromEnvironment($this->pdo)->all(),
            (new AnchorStore($this->pdo))->summary(),
            $session->csrfToken(),
            $request->query('error'),
            $request->query('motivo'),
        ));
    }

    /**
     * `POST /admin/anclaje`: activa un anclaje público.
     *
     * Tres puertas antes de tocar nada, y las tres son necesarias: sesión de administrador, token
     * del formulario y la confirmación escrita. La casilla sola no basta —una casilla premarcada
     * no es una decisión— y por eso se exige la palabra, que es lo que llega también por la línea
     * de órdenes (`bin/seal-provider --activate-anchor=… --confirm=PUBLICAR`).
     *
     * El producto nunca activa un anclaje por su cuenta: esta ruta es la única que lo hace, y lo
     * hace porque alguien lo pidió por escrito.
     */
    private function activateAnchor(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/anclaje?error=csrf');
        }
        if ($request->post('entiendo') !== '1') {
            return Response::redirect('/admin/anclaje?error=confirmacion');
        }

        try {
            ProviderRegistry::fromEnvironment($this->pdo)->activatePublicAnchor(
                $request->post('proveedor'),
                $request->post('confirmacion'),
            );
        } catch (ProviderRefused $e) {
            return Response::redirect('/admin/anclaje?error=datos&motivo=' . rawurlencode($e->getMessage()));
        }

        return Response::redirect('/admin/anclaje?error=activado');
    }
    private function createSite(Request $request, Session $session): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/centros?error=csrf');
        }

        try {
            (new Staff($this->pdo))->createSite(
                $request->post('codigo'),
                $request->post('nombre'),
                $request->post('zona'),
            );
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/admin/centros?error=datos&motivo=' . rawurlencode($e->getMessage()));
        } catch (PDOException $e) {
            if ($e->getCode() === '23505') {
                return Response::redirect('/admin/centros?error=existe');
            }
            throw $e;
        }

        return Response::redirect('/admin/centros?error=alta');
    }

    private function toggleWorker(Request $request, Session $session, string $code, bool $active): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/trabajadores?error=csrf');
        }

        try {
            (new Staff($this->pdo))->setWorkerActive($code, $active);
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/admin/trabajadores?error=datos&motivo=' . rawurlencode($e->getMessage()));
        }

        return Response::redirect('/admin/trabajadores');
    }

    private function toggleSite(Request $request, Session $session, string $code, bool $active): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/centros?error=csrf');
        }

        try {
            (new Staff($this->pdo))->setSiteActive($code, $active);
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/admin/centros?error=datos&motivo=' . rawurlencode($e->getMessage()));
        }

        return Response::redirect('/admin/centros');
    }

    private function resetPassword(Request $request, Session $session, string $code): Response
    {
        $actor = $this->requireAdmin($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }
        if (! $session->csrfIsValid($request->post('_csrf'))) {
            return Response::redirect('/admin/trabajadores?error=csrf');
        }

        try {
            (new Staff($this->pdo))->setPassword($code, $request->post('contrasena'));
        } catch (InvalidArgumentException $e) {
            return Response::redirect('/admin/trabajadores?error=datos&motivo=' . rawurlencode($e->getMessage()));
        }

        return Response::redirect('/admin/trabajadores?error=cambio');
    }

    /**
     * El recibo de una marca (`GET /recibos/<punch_uid>`): el paquete de evidencia que arma
     * `Ledger::issueEvidenceBundle()`, servido tal cual se registró, para que se pueda
     * verificar fuera de aquí con `bin/verify-receipt` —sin nuestra base y sin nuestra red—.
     *
     * Quién puede: el alcance es el mismo que el de las marcas (`PunchReader`); un trabajador
     * sólo descarga sus recibos, y pedir el de otra persona es un 403, no un 404 silencioso
     * que oculte si existe.
     *
     * Cada descarga **registra** el paquete en `evidence_bundle` (append-only): queda dicho
     * qué se emitió y con qué hash, aunque el fichero se pierda.
     */
    private function receipt(Session $session, string $punchUid): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return $this->sessionExpired();
        }

        $ledger = new Ledger($this->pdo);
        $missing = static fn (): Response => Response::html(
            Views::message('Recibo', 'Esa marca no existe en este libro.'),
            404,
        );

        try {
            Uuid::assert($punchUid, 'punch_uid');
        } catch (InvalidArgumentException) {
            return $missing();
        }

        $row = $ledger->punchRow($punchUid);
        if ($row === null) {
            return $missing();
        }
        if (! $actor->mayReadPunchesOf($row['worker_code'])) {
            throw AccessDenied::because(sprintf(
                'La cuenta %s sólo puede descargar sus propios recibos.',
                $actor->code,
            ));
        }

        $bundle = $ledger->issueEvidenceBundle($punchUid);

        return Response::jsonDownload($bundle['canonical'], 'recibo-' . $punchUid . '.json');
    }

    private function actor(Session $session): ?Actor
    {
        return (new Auth($this->pdo))->actorFor($session->accountUid());
    }

    /** Devuelve el actor administrador, o null si no hay sesión. Si no es admin, 403. */
    private function requireAdmin(Session $session): ?Actor
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return null;
        }
        if (! $actor->canAdminister()) {
            throw AccessDenied::because('Sólo el rol administrador da de alta personas y centros.');
        }

        return $actor;
    }

    /** Devuelve el actor que puede corregir marcas, o null si no hay sesión. Si no puede, 403. */
    private function requireCorrector(Session $session): ?Actor
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return null;
        }
        if (! $actor->mayCorrectPunches()) {
            throw AccessDenied::because(
                'Sólo supervisión y administración corrigen marcas: quien ficha no corrige las suyas.'
            );
        }

        return $actor;
    }

    private function sessionExpired(): Response
    {
        return Response::redirect('/entrar?motivo=sesion');
    }

    /** Cookie de sesión: sin JavaScript, sin envío entre sitios, y Secure cuando hay HTTPS. */
    private static function sessionCookie(string $value, bool $secure): string
    {
        return Session::COOKIE_NAME . '=' . rawurlencode($value)
            . '; Path=/; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : '');
    }

    private static function clearedCookie(bool $secure): string
    {
        return Session::COOKIE_NAME . '=; Path=/; Max-Age=0; Expires=Thu, 01 Jan 1970 00:00:00 GMT'
            . '; HttpOnly; SameSite=Lax' . ($secure ? '; Secure' : '');
    }

    private function serverInstant(): string
    {
        if ($this->serverInstant === null) {
            // La hora es la de PostgreSQL, en UTC y con microsegundos: es la misma que
            // decide la hora de una marca, no la del proceso web.
            $this->serverInstant = Instant::toCanonical(Instant::serverClock($this->pdo)['instant']);
        }

        return $this->serverInstant;
    }
}
