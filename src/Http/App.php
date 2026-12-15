<?php

declare(strict_types=1);

namespace OpenClockIn\Http;

use InvalidArgumentException;
use OpenClockIn\AccessDenied;
use OpenClockIn\Actor;
use OpenClockIn\Auth;
use OpenClockIn\Estado;
use OpenClockIn\Fichaje;
use OpenClockIn\FichajeRechazado;
use OpenClockIn\Informe;
use OpenClockIn\Instant;
use OpenClockIn\LoginRejected;
use OpenClockIn\PunchReader;
use OpenClockIn\Portal;
use OpenClockIn\Role;
use OpenClockIn\Salud;
use OpenClockIn\Session;
use OpenClockIn\Staff;
use OpenClockIn\TipoMarca;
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

    private readonly string $migrationsDirectory;

    /**
     * @param string|null $migrationsDirectory dónde están los `*.up.sql`; `/salud` los compara
     *                                         con lo aplicado para saber si el esquema va al día
     */
    public function __construct(private readonly PDO $pdo, ?string $migrationsDirectory = null)
    {
        $this->migrationsDirectory = $migrationsDirectory ?? dirname(__DIR__, 2) . '/db/migrations';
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
        $workerMatch = $method === 'POST'
            && preg_match('#^/admin/trabajadores/([^/]+)/(activar|desactivar)$#', $path, $workerAction) === 1;
        $siteMatch = $method === 'POST'
            && preg_match('#^/admin/centros/([^/]+)/(activar|desactivar)$#', $path, $siteAction) === 1;
        $passwordMatch = $method === 'POST'
            && preg_match('#^/admin/trabajadores/([^/]+)/clave$#', $path, $passwordAction) === 1;

        $response = match (true) {
            $path === '/entrar' && $method === 'POST' => $this->login($request, $session),
            $path === '/entrar' => $this->loginForm($request, $session),
            $path === '/salir' && $method === 'POST' => $this->logout($request, $session),
            $path === '/informe' && $method === 'GET' => $this->informe($request, $session),
            $path === '/informe.csv' && $method === 'GET' => $this->informeCsv($request, $session),
            $path === '/fichar' && $method === 'POST' => $this->fichar($request, $session),
            $path === '/fichar' => $this->ficharForm($request, $session),
            $path === '/api/estado' && $method === 'GET' => $this->estado($request, $session),
            $path === '/api/admin/portal' && $method === 'GET' => $this->portal($request, $session),
            $path === '/api/informe' && $method === 'GET' => $this->informeJson($request, $session),
            $path === '/', $path === '/panel' => $this->panel($session),
            $path === '/marcas' => $this->punches($request, $session),
            $path === '/admin/trabajadores' && $method === 'POST' => $this->createWorker($request, $session),
            $path === '/admin/trabajadores' => $this->workers($request, $session),
            $path === '/admin/centros' && $method === 'POST' => $this->createSite($request, $session),
            $path === '/admin/centros' => $this->sites($request, $session),
            $workerMatch => $this->toggleWorker($request, $session, rawurldecode($workerAction[1]), $workerAction[2] === 'activar'),
            $siteMatch => $this->toggleSite($request, $session, rawurldecode($siteAction[1]), $siteAction[2] === 'activar'),
            $passwordMatch => $this->resetPassword($request, $session, rawurldecode($passwordAction[1])),
            $path === '/salir' || $path === '/api/estado' || $path === '/informe' || $path === '/informe.csv'
                || $path === '/api/admin/portal' || $path === '/api/informe'
                || str_starts_with($path, '/admin/') => Response::html(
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
     * `GET /salud`: público, sin sesión y sin escribir en la base. Es lo que mira el
     * healthcheck del contenedor y la verificación del reinicio diario del demo, así que
     * contesta 200 sólo si la base responde, las migraciones están al día y la semilla está
     * puesta (ver `Salud`). El cuerpo es corto a propósito: `{"ok":true,"migraciones":"0004",
     * "trabajadores":6}`.
     */
    private function health(): Response
    {
        $demoSite = getenv('OPENCLOCKIN_DEMO_SITE');
        $salud = (new Salud(
            $this->pdo,
            $this->migrationsDirectory,
            is_string($demoSite) && $demoSite !== '' ? $demoSite : Salud::DEMO_SITE_POR_DEFECTO,
        ))->estado();

        return Response::json($salud['body'], $salud['status']);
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
     * El portal administrativo en JSON: trabajadores, estado del día y marcas con su sello.
     *
     * Es la misma información que pintan `/admin` y `/admin/turnos` en la interfaz Nuxt, que
     * no habla con la base: pide, pinta y reenvía. Aquí no se calculan horas trabajadas —eso
     * es `/api/informe`— para que las dos pantallas no puedan contar cosas distintas.
     *
     * Sin sesión contesta `401` y no un `303`: el que pregunta es un cliente JSON, y una
     * redirección a un formulario de entrada no le sirve de nada.
     */
    private function portal(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::json(['error' => 'sesion', 'detalle' => 'Hace falta sesión para leer el portal.'], 401);
        }
        if (! $actor->role->mayReadOthersPunches()) {
            return Response::json(['error' => 'permiso', 'detalle' => 'Sólo supervisor o administrador leen el portal.'], 403);
        }

        try {
            $portal = (new Portal($this->pdo))->build($actor, $request->query('dia'), $request->query('centro'));
        } catch (InvalidArgumentException $e) {
            return Response::json(['error' => 'datos', 'detalle' => $e->getMessage()], 400);
        }

        return Response::json($portal);
    }

    /**
     * El informe del periodo en JSON: lo mismo que sirve `/informe` en pantalla y `/informe.csv`
     * en hoja de cálculo, con la forma que ya devuelve `Informe::build()` y las etiquetas de las
     * incidencias que publica la propia pieza. La pantalla `/admin/informe` no reescribe ni una
     * cifra: pinta esto.
     *
     * El alcance por rol lo decide el dominio (`Informe::alcance`): un trabajador sólo ve sus
     * horas y pedir otro código es `403`, también por esta ruta.
     */
    private function informeJson(Request $request, Session $session): Response
    {
        $actor = $this->actor($session);
        if ($actor === null) {
            return Response::json(['error' => 'sesion', 'detalle' => 'Hace falta sesión para leer el informe.'], 401);
        }

        try {
            $informe = $this->informeDelPeriodo($actor, $request);
        } catch (AccessDenied $e) {
            return Response::json(['error' => 'permiso', 'detalle' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return Response::json(['error' => 'datos', 'detalle' => $e->getMessage()], 400);
        }

        return Response::json($informe + ['incidencias_etiqueta' => Informe::INCIDENCIA_ETIQUETA]);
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

        try {
            $punches = (new PunchReader($this->pdo))->recent($actor, $request->query('worker_code'), 200);
        } catch (InvalidArgumentException $e) {
            return Response::html(Views::message('Sin marcas que mostrar', $e->getMessage()), 400);
        }

        $code = $request->query('worker_code') !== '' ? $request->query('worker_code') : (string) $actor->workerCode;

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
