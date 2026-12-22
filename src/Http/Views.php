<?php

declare(strict_types=1);

namespace OpenClockIn\Http;

use OpenClockIn\Actor;
use OpenClockIn\Anchor\SealLevel;
use OpenClockIn\Informe;
use OpenClockIn\TipoMarca;
use OpenClockIn\Uuid;

/**
 * HTML que sirve PHP, sin motor de plantillas: siete pantallas y un layout.
 *
 * Todo lo que viene de la base se escapa con `e()`; no hay una sola interpolación cruda.
 * Y los textos sólo dicen hechos comprobables: «con constancia de tiempo» o «en cola de
 * sellado», nunca que algo esté «sellado» si no hay token, ni afirmaciones de cumplimiento
 * normativo (esas las redacta `compliance`).
 */
final class Views
{
    /** Traducción de los códigos que viajan en `?error=`. */
    private const MENSAJES = [
        'csrf' => 'El formulario caducó antes de enviarse. Vuelve a intentarlo.',
        'credenciales' => 'El código de acceso o la contraseña no coinciden.',
        'bloqueo' => 'Demasiados intentos fallidos: la cuenta está bloqueada unos minutos.',
        'inactiva' => 'La cuenta no está activa. Pide a un administrador que la reactive.',
        'sesion' => 'Tu sesión terminó. Vuelve a entrar.',
        'datos' => 'Revisa los datos: hay un campo que no es válido.',
        'existe' => 'Ese código ya está dado de alta.',
        'alta' => 'Alta hecha.',
        'cambio' => 'Contraseña restablecida. Las sesiones abiertas de esa cuenta se cerraron.',
        'tipo' => 'Ese tipo de marca no existe.',
        'centro' => 'No se pudo decidir el centro de trabajo de la marca: falta o no está disponible.',
        'idem' => 'El formulario llegó sin una clave de envío válida. Vuelve a cargar la página y reintenta.',
        'sinpersona' => 'Esta cuenta no representa a una persona que fiche.',
        'motivo' => 'El motivo de la corrección es obligatorio: hay que explicar por qué se corrige la marca (3 caracteres como mínimo).',
        'marca' => 'Esa marca no existe en el registro.',
        'yacorregida' => 'Esa marca ya está corregida: para cambiarla otra vez se corrige la marca que la sustituye.',
        'hora' => 'La hora corregida no es válida: usa HH:MM en formato de 24 horas.',
        'dia' => 'El día de trabajo no es válido: usa el calendario (AAAA-MM-DD).',
        'corregida' => 'Corrección registrada: la marca original no se tocó y queda la nueva con su autor y su motivo.',
        'activado' => 'Anclaje público activado. Sólo se publica la huella de cada marca nueva, y ya no se puede deshacer.',
        'confirmacion' => 'Para activar un anclaje público hay que confirmarlo por escrito: es irreversible.',
    ];

    private const TIPOS = [
        'in' => 'entrada',
        'out' => 'salida',
        'meal_start' => 'inicio de comida',
        'meal_end' => 'fin de comida',
        'break_start' => 'inicio de pausa',
        'break_end' => 'fin de pausa',
    ];

    public static function login(string $csrf, string $error = '', string $motivo = ''): string
    {
        $aviso = self::aviso($error, $motivo);

        $content = '<section class="corta"><h1>Entrar</h1>'
            . $aviso
            . '<form method="post" action="/entrar">'
            . self::csrf($csrf)
            . '<p><label for="codigo">Código de acceso</label>'
            . '<input id="codigo" name="codigo" autocomplete="username" required autofocus></p>'
            . '<p><label for="contrasena">Contraseña</label>'
            . '<input id="contrasena" name="contrasena" type="password" autocomplete="current-password" required></p>'
            . '<button type="submit">Entrar</button>'
            . '</form>'
            . '<p class="nota">La v1 no manda correo: si olvidaste tu contraseña, pide a un administrador '
            . 'que la restablezca. Las personas que fichan en el terminal del centro no necesitan entrar aquí.</p>'
            . '</section>';

        return self::layout('Entrar', $content, null, $csrf);
    }

    /**
     * Página de fichaje sin JavaScript: la misma información que `/api/estado`, servida
     * como HTML. Es el camino que funciona sin la interfaz Nuxt; con ella en marcha, la
     * pantalla es la de Nuxt.
     *
     * @param array<string, mixed> $estado
     */
    public static function fichar(Actor $actor, array $estado, string $csrf, string $error = ''): string
    {
        $servidor = is_array($estado['servidor'] ?? null) ? $estado['servidor'] : [];
        $centro = is_array($estado['centro'] ?? null) ? $estado['centro'] : null;

        $content = '<section><h1>Fichar</h1>' . self::aviso($error)
            . '<p class="nota">Hora del servidor: <strong>' . self::e((string) ($servidor['ahoraUtc'] ?? '')) . '</strong>'
            . ' · Día de trabajo en ' . self::e((string) ($servidor['zona'] ?? '')) . ': '
            . self::e((string) ($servidor['dia'] ?? ''))
            . ($centro === null ? '' : ' · Centro: ' . self::e((string) ($centro['nombre'] ?? '')))
            . '</p>';

        $confirmacion = is_array($estado['confirmacion'] ?? null) ? $estado['confirmacion'] : null;
        if ($confirmacion !== null) {
            $marca = is_array($confirmacion['marca'] ?? null) ? $confirmacion['marca'] : [];
            $sello = is_array($marca['sello'] ?? null) ? $marca['sello'] : [];
            $content .= '<p class="aviso" role="status"><strong>Marca registrada</strong>: '
                . self::e((string) ($marca['etiqueta'] ?? '')) . ' a las '
                . self::e((string) ($marca['servidorUtc'] ?? '')) . ' (UTC).'
                . ($confirmacion['duplicada'] ?? false
                    ? ' Este envío ya estaba registrado: no se creó otra marca.'
                    : '')
                . '</p>'
                . '<p class="nota">Constancia: '
                . (($sello['estado'] ?? '') === 'sellada' ? 'con constancia de tiempo' : 'en cola de sellado')
                . ' · hash ' . self::e(substr((string) ($marca['hash'] ?? ''), 0, 16)) . '…</p>';
        }

        $turno = is_array($estado['turno'] ?? null) ? $estado['turno'] : null;
        if ($turno !== null) {
            $content .= '<p class="nota">Turno abierto desde '
                . self::e((string) ($turno['inicioUtc'] ?? '')) . ' · trabajado '
                . self::e((string) intdiv((int) ($turno['trabajadoSeg'] ?? 0), 60)) . ' min'
                . (($turno['enComida'] ?? false) ? ' · en comida' : '')
                . (($turno['enPausa'] ?? false) ? ' · en pausa' : '')
                . '</p>';
        }

        $acciones = is_array($estado['acciones'] ?? null) ? $estado['acciones'] : [];
        $principal = is_array($acciones['principal'] ?? null) ? $acciones['principal'] : null;
        $secundarias = is_array($acciones['secundarias'] ?? null) ? $acciones['secundarias'] : [];

        if ($principal === null) {
            $content .= '<p class="nota">Esta cuenta no tiene acciones de fichaje.</p>';
        } else {
            $content .= self::formFichaje($principal, $csrf, $centro);
            foreach ($secundarias as $accion) {
                if (is_array($accion)) {
                    $content .= self::formFichaje($accion, $csrf, $centro);
                }
            }
        }

        $content .= '<p class="nota">La hora la pone el servidor: la de tu dispositivo no decide nada '
            . 'y el envío repetido no crea otra marca.</p>'
            . '</section>';

        return self::layout('Fichar', $content, $actor, $csrf);
    }

    /**
     * Un botón de fichaje con su propio `_idem`: dos botones de la misma pantalla no son
     * el mismo envío, así que no pueden compartir clave.
     *
     * @param array<string, mixed> $accion
     * @param array<string, mixed>|null $centro
     */
    private static function formFichaje(array $accion, string $csrf, ?array $centro): string
    {
        return '<form method="post" action="/fichar">'
            . self::csrf($csrf)
            . '<input type="hidden" name="_idem" value="' . self::e(Uuid::v4()) . '">'
            . '<input type="hidden" name="tipo" value="' . self::e((string) ($accion['tipo'] ?? '')) . '">'
            . ($centro === null
                ? ''
                : '<input type="hidden" name="centro" value="' . self::e((string) ($centro['token'] ?? '')) . '">')
            . '<button type="submit">' . self::e((string) ($accion['etiqueta'] ?? 'Fichar')) . '</button>'
            . '<span class="nota"> ' . self::e((string) ($accion['detalle'] ?? '')) . '</span>'
            . '</form>';
    }

    /** @param list<array{uid: string, worker_code: string, kind: string, occurred_at: string, origin: string, sealed: bool}> $punches */
    public static function panel(Actor $actor, array $punches, string $csrf): string
    {
        $content = '<section><h1>Hola, ' . self::e($actor->code) . '</h1>'
            . '<p class="nota">Rol: <strong>' . self::e($actor->role->value) . '</strong>'
            . ($actor->workerCode === null ? '' : ' · Fichas como <strong>' . self::e($actor->workerCode) . '</strong>')
            . '</p>';

        if ($actor->canAdminister()) {
            $content .= '<h2>Administración</h2><ul>'
                . '<li><a href="/admin/trabajadores">Personas</a> — alta, desactivación y contraseñas.</li>'
                . '<li><a href="/admin/centros">Centros de trabajo</a> — alta y desactivación.</li>'
                . '<li><a href="/admin/alternativas">Registro alternativo</a> — marcas capturadas sin red o en fichero, con su desvío de reloj.</li>'
                . '</ul>';
        }

        if ($actor->workerCode === null) {
            $content .= '<p class="nota">Esta cuenta no está enlazada a una persona que fiche, así que no tiene marcas propias. '
                . '<a href="/marcas">Consulta las marcas de un trabajador</a>.</p>';
        } else {
            $content .= '<h2>Tus últimas marcas</h2>'
                . self::tablaMarcas($punches)
                . '<p><a href="/marcas">Ver todas tus marcas</a></p>';
        }

        return self::layout('Panel', $content . '</section>', $actor, $csrf);
    }

    /** @param list<array{uid: string, worker_code: string, kind: string, occurred_at: string, origin: string, sealed: bool}> $punches */
    public static function punches(Actor $actor, array $punches, string $workerCode, string $csrf, string $error = '', string $motivo = ''): string
    {
        $content = '<section><h1>Marcas</h1>' . self::aviso($error, $motivo);

        if ($actor->canAdminister() || $actor->role->mayReadOthersPunches()) {
            $content .= '<form method="get" action="/marcas">'
                . '<p><label for="worker_code">Código del trabajador</label>'
                . '<input id="worker_code" name="worker_code" value="' . self::e($workerCode) . '"> '
                . '<button type="submit">Consultar</button></p></form>';
        }

        $content .= ($workerCode === ''
            ? '<p class="nota">Escribe el código del trabajador y pulsa «Consultar» para ver sus marcas.</p>'
            : '<p class="nota">' . self::e($workerCode) . '</p>' . self::tablaMarcas($punches))
            . '</section>';

        return self::layout('Marcas', $content, $actor, $csrf);
    }

    /**
     * Pantalla de corrección: buscar persona y día, ver sus marcas y corregir una.
     *
     * Lo que se pinta y lo que no:
     *  · una marca corregida muestra **quién** la corrigió, **cuándo** y **por qué**; no
     *    ofrece corregirla otra vez, porque la cadena es lineal;
     *  · una marca vigente ofrece el formulario, y ese formulario **no lleva campo de
     *    autor**: el autor es la cuenta de la sesión;
     *  · no hay ningún botón de editar ni de borrar una marca. La base tampoco lo
     *    aceptaría (trigger `punch_append_only`), pero la pantalla ni lo intenta.
     *
     * @param list<array{uid: string, worker_code: string, kind: string, tipo: string, occurred_at: string, occurred_local: string, origin: string, supersedes: string|null, sealed: bool, corrected: bool, superseded_by: string|null, correction_author: string|null, correction_reason: string|null, corrected_at_local: string|null, correctable: bool}> $punches
     */
    public static function correcciones(
        Actor $actor,
        array $punches,
        string $workerCode,
        string $dia,
        string $csrf,
        string $error = '',
        string $motivo = '',
    ): string {
        $content = '<section><h1>Corregir marca</h1>' . self::aviso($error, $motivo)
            . '<p class="nota">Corregir no edita la marca: escribe una marca nueva que la sustituye y deja '
            . 'la original como estaba, con el autor y el motivo en el registro. Una marca ya corregida no se '
            . 'corrige otra vez: se corrige la marca que la sustituye.</p>'
            . '<form method="get" action="/corregir-marca">'
            . '<p><label for="correccion-codigo">Código del trabajador</label>'
            . '<input id="correccion-codigo" name="worker_code" value="' . self::e($workerCode) . '" required placeholder="EMP-001">'
            . '<label for="correccion-dia">Día de trabajo (vacío = el último con marcas)</label>'
            . '<input id="correccion-dia" name="dia" type="date" value="' . self::e($dia) . '">'
            . '<button type="submit">Buscar</button></p></form>';

        if ($workerCode !== '') {
            $content .= '<h2>' . self::e($workerCode)
                . ($dia === '' ? '' : ' · ' . self::e($dia))
                . '</h2>'
                . self::tablaCorrecciones($punches, $workerCode, $dia, $csrf);
        }

        return self::layout('Corregir marca', $content . '</section>', $actor, $csrf);
    }

    /**
     * @param list<array{uid: string, worker_code: string, kind: string, tipo: string, occurred_at: string, occurred_local: string, origin: string, supersedes: string|null, sealed: bool, corrected: bool, superseded_by: string|null, correction_author: string|null, correction_reason: string|null, corrected_at_local: string|null, correctable: bool}> $punches
     */
    private static function tablaCorrecciones(array $punches, string $workerCode, string $dia, string $csrf): string
    {
        if ($punches === []) {
            return '<p class="nota">No hay marcas de ' . self::e($workerCode) . ' ese día.</p>';
        }

        $rows = '';
        foreach ($punches as $punch) {
            $rows .= '<tr>'
                . '<td>' . self::e($punch['occurred_local'])
                . '<br><span class="nota">' . self::e($punch['occurred_at']) . '</span></td>'
                . '<td>' . self::e(TipoMarca::etiqueta($punch['tipo'])) . '</td>'
                . '<td>' . self::e(self::origenDeMarca($punch)) . '</td>'
                . '<td>' . ($punch['corrected'] ? 'corregida' : 'vigente')
                . ($punch['supersedes'] === null
                    ? ''
                    : '<br><span class="nota">sustituye a ' . self::e(substr((string) $punch['supersedes'], 0, 8)) . '…</span>')
                . '</td>'
                . '<td>' . self::correccionDeLaMarca($punch, $workerCode, $dia, $csrf) . '</td>'
                . '</tr>';
        }

        return '<table><thead><tr><th>Hora del centro (UTC)</th><th>Marca</th><th>Origen</th>'
            . '<th>Estado</th><th>Corrección</th></tr></thead><tbody>' . $rows . '</tbody></table>';
    }

    /**
     * @param array{uid: string, tipo: string, occurred_local: string, corrected: bool, correction_author: string|null, correction_reason: string|null, corrected_at_local: string|null} $punch
     */
    private static function correccionDeLaMarca(array $punch, string $workerCode, string $dia, string $csrf): string
    {
        if ($punch['corrected']) {
            return '<span class="nota">por <strong>' . self::e((string) $punch['correction_author']) . '</strong>'
                . ($punch['corrected_at_local'] === null ? '' : ' el ' . self::e((string) $punch['corrected_at_local']))
                . '</span><br>' . self::e((string) $punch['correction_reason']);
        }

        $uid = self::e($punch['uid']);

        return '<form method="post" action="/corregir-marca">'
            . self::csrf($csrf)
            . '<input type="hidden" name="marca" value="' . $uid . '">'
            . '<input type="hidden" name="worker_code" value="' . self::e($workerCode) . '">'
            . '<input type="hidden" name="dia" value="' . self::e($dia) . '">'
            . '<label class="oculto" for="tipo-' . $uid . '">Tipo de la marca corregida</label>'
            . '<select id="tipo-' . $uid . '" name="tipo">' . self::opcionesTipo($punch['tipo']) . '</select>'
            . '<label class="oculto" for="hora-' . $uid . '">Hora corregida (HH:MM)</label>'
            . '<input id="hora-' . $uid . '" name="hora" value="' . self::e($punch['occurred_local']) . '"'
            . ' pattern="([01][0-9]|2[0-3]):[0-5][0-9]" size="5" required>'
            . '<label class="oculto" for="motivo-' . $uid . '">Motivo de la corrección</label>'
            . '<input id="motivo-' . $uid . '" name="motivo" required maxlength="1000" placeholder="por qué se corrige">'
            . '<button type="submit">Corregir</button></form>';
    }

    /** Los seis tipos, con el de la marca corregida preseleccionado. */
    private static function opcionesTipo(string $actual): string
    {
        $options = '';
        foreach (TipoMarca::INTERFAZ as $tipo) {
            $options .= '<option value="' . self::e($tipo) . '"' . ($tipo === $actual ? ' selected' : '') . '>'
                . self::e(TipoMarca::etiqueta($tipo)) . '</option>';
        }

        return $options;
    }

    /** @param list<array{code: string, full_name: string, active: bool, role: string|null, login: string|null, has_pin: bool}> $workers */
    public static function workers(Actor $actor, array $workers, string $csrf, string $error = '', string $motivo = ''): string
    {
        $rows = '';
        foreach ($workers as $worker) {
            $rows .= '<tr>'
                . '<td>' . self::e($worker['code']) . '</td>'
                . '<td>' . self::e($worker['full_name']) . '</td>'
                . '<td>' . self::e($worker['login'] ?? '—') . '</td>'
                . '<td>' . self::e($worker['role'] ?? '—') . '</td>'
                . '<td>' . ($worker['active'] ? 'activa' : 'desactivada') . '</td>'
                . '<td>' . ($worker['has_pin'] ? 'con PIN' : 'sin PIN') . '</td>'
                . '<td><form method="post" action="/admin/trabajadores/' . self::e(rawurlencode($worker['code']))
                . ($worker['active'] ? '/desactivar' : '/activar') . '">' . self::csrf($csrf)
                . '<button type="submit">' . ($worker['active'] ? 'Desactivar' : 'Reactivar') . '</button></form>'
                . '<form method="post" action="/admin/trabajadores/' . self::e(rawurlencode($worker['code'])) . '/clave">'
                . self::csrf($csrf)
                . '<label class="oculto" for="clave-' . self::e($worker['code']) . '">Nueva contraseña</label>'
                . '<input id="clave-' . self::e($worker['code']) . '" name="contrasena" type="password" placeholder="nueva contraseña">'
                . '<button type="submit">Restablecer</button></form></td>'
                . '</tr>';
        }

        $content = '<section><h1>Personas</h1>' . self::aviso($error, $motivo)
            . '<table><thead><tr><th>Código</th><th>Nombre</th><th>Acceso</th><th>Rol</th><th>Cuenta</th><th>Terminal</th><th></th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>'
            . '<h2>Alta</h2>'
            . '<form method="post" action="/admin/trabajadores">' . self::csrf($csrf)
            . '<p><label for="alta-codigo">Código del trabajador</label>'
            . '<input id="alta-codigo" name="codigo" required placeholder="EMP-001"></p>'
            . '<p><label for="alta-nombre">Nombre completo</label>'
            . '<input id="alta-nombre" name="nombre" required></p>'
            . '<p><label for="alta-acceso">Código de acceso (vacío = el mismo)</label>'
            . '<input id="alta-acceso" name="acceso" autocomplete="off"></p>'
            . '<p><label for="alta-rol">Rol</label><select id="alta-rol" name="rol">'
            . '<option value="worker">trabajador</option><option value="supervisor">supervisor</option>'
            . '<option value="admin">administrador</option></select></p>'
            . '<p><label for="alta-clave">Contraseña inicial</label>'
            . '<input id="alta-clave" name="contrasena" type="password" autocomplete="new-password" required></p>'
            . '<p><label for="alta-pin">PIN del terminal (4 dígitos, opcional)</label>'
            . '<input id="alta-pin" name="pin" inputmode="numeric" pattern="[0-9]{4}" autocomplete="off"></p>'
            . '<button type="submit">Dar de alta</button></form>'
            . '<p class="nota">Sin correo saliente: la contraseña la asigna y la restablece quien administra.</p>'
            . '</section>';

        return self::layout('Personas', $content, $actor, $csrf);
    }

    /** @param list<array{code: string, name: string, timezone: string, active: bool}> $sites */
    public static function sites(Actor $actor, array $sites, string $csrf, string $error = '', string $motivo = ''): string
    {
        $rows = '';
        foreach ($sites as $site) {
            $rows .= '<tr>'
                . '<td>' . self::e($site['code']) . '</td>'
                . '<td>' . self::e($site['name']) . '</td>'
                . '<td>' . self::e($site['timezone']) . '</td>'
                . '<td>' . ($site['active'] ? 'activo' : 'desactivado') . '</td>'
                . '<td><form method="post" action="/admin/centros/' . self::e(rawurlencode($site['code']))
                . ($site['active'] ? '/desactivar' : '/activar') . '">' . self::csrf($csrf)
                . '<button type="submit">' . ($site['active'] ? 'Desactivar' : 'Reactivar') . '</button></form></td>'
                . '</tr>';
        }

        $content = '<section><h1>Centros de trabajo</h1>' . self::aviso($error, $motivo)
            . '<table><thead><tr><th>Código</th><th>Nombre</th><th>Zona horaria</th><th>Estado</th><th></th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>'
            . '<h2>Alta</h2>'
            . '<form method="post" action="/admin/centros">' . self::csrf($csrf)
            . '<p><label for="centro-codigo">Código</label><input id="centro-codigo" name="codigo" required placeholder="MTY-01"></p>'
            . '<p><label for="centro-nombre">Nombre</label><input id="centro-nombre" name="nombre" required></p>'
            . '<p><label for="centro-zona">Zona horaria IANA</label>'
            . '<input id="centro-zona" name="zona" required value="America/Mexico_City" placeholder="America/Monterrey"></p>'
            . '<button type="submit">Dar de alta</button></form>'
            . '<p class="nota">La zona horaria decide el día de trabajo de una marca; la hora se guarda siempre en UTC.</p>'
            . '</section>';

        return self::layout('Centros', $content, $actor, $csrf);
    }

    /**
     * Bandeja del registro alternativo: lo que se capturó sin red y lo que ya entró al libro.
     *
     * Una marca alterna no se pinta como una en línea: lleva su estado, su desvío de reloj y
     * su hora de incorporación. Lo pendiente sale arriba para que nadie lo pierda de vista.
     *
     * @param list<array<string, mixed>> $eventos
     * @param array{pendientes: int, incorporadas: int} $resumen
     */
    public static function alternativas(Actor $actor, array $eventos, array $resumen, string $csrf): string
    {
        $filas = '';
        foreach ($eventos as $evento) {
            $desvio = (int) ($evento['clock_offset_seconds'] ?? 0);
            $filas .= '<tr>'
                . '<td>' . (($evento['pendiente'] ?? false) ? '<strong>pendiente</strong>' : 'incorporada') . '</td>'
                . '<td>' . self::e((string) $evento['worker_code']) . '</td>'
                . '<td>' . self::e((string) $evento['site_code']) . '</td>'
                . '<td>' . self::e(self::TIPOS[$evento['kind']] ?? (string) $evento['kind']) . '</td>'
                . '<td>' . self::e((string) $evento['occurred_at']) . '</td>'
                . '<td>' . self::e((string) $evento['captured_at']) . '</td>'
                . '<td>' . self::e(sprintf('%+d s', $desvio)) . '</td>'
                . '<td>' . self::e($evento['incorporated_at'] === null ? '—' : (string) $evento['incorporated_at']) . '</td>'
                . '<td>' . self::e((string) $evento['source'] . ' · ' . (string) $evento['terminal_code']) . '</td>'
                . '</tr>';
        }

        $content = '<section><h1>Registro alternativo</h1>'
            . '<p class="nota">Marcas capturadas sin red en un terminal o en un fichero de contingencia. '
            . 'Se incorporan al libro conservando su hora original; la hora de incorporación y el desvío '
            . 'declarado del reloj quedan a la vista. Un evento repetido no crea otra marca.</p>'
            . '<p class="nota">Pendientes: <strong>' . (int) ($resumen['pendientes'] ?? 0)
            . '</strong> · incorporadas: <strong>' . (int) ($resumen['incorporadas'] ?? 0) . '</strong></p>'
            . ($eventos === []
                ? '<p class="nota">Todavía no hay eventos alternativos en esta instalación.</p>'
                : '<table><thead><tr><th>Estado</th><th>Persona</th><th>Centro</th><th>Marca</th>'
                    . '<th>Hora original (UTC)</th><th>Capturada (UTC)</th><th>Desvío del reloj</th>'
                    . '<th>Incorporada (UTC)</th><th>Fuente · terminal</th></tr></thead><tbody>'
                    . $filas . '</tbody></table>')
            . '<p class="nota">El documento de la Disposición Cuarta (<a href="/registro.csv">CSV</a> · '
            . '<a href="/registro.json">JSON</a>) declara en cada fila si el registro fue alternativo.</p>'
            . '</section>';

        return self::layout('Registro alternativo', $content, $actor, $csrf);
    }

    /**
     * La pantalla del anclaje público.
     *
     * Dice tres cosas y en este orden, porque el orden importa: qué es un anclaje público (y qué
     * **no** es), que publicar una huella no se puede deshacer, y qué hay contratado hoy. La
     * confirmación es escribir la palabra, no marcar una casilla: una casilla premarcada no es
     * una decisión y esto no tiene vuelta atrás.
     *
     * Ninguna frase de esta pantalla llama «certificado», «cumplimiento» ni «NOM-151» a un
     * anclaje; la única mención a NOM-151 es la que dice que **no** lo es, y los textos de cada
     * nivel salen de `SealLevel` (pendientes de la redacción de `compliance`).
     *
     * @param list<array<string, mixed>> $providers
     * @param array{pending: int, confirmed: int, punches: int} $anchors
     */
    public static function anchors(
        Actor $actor,
        array $providers,
        array $anchors,
        string $csrf,
        string $error = '',
        string $motivo = '',
    ): string {
        $rows = '';
        $form = '';

        foreach ($providers as $provider) {
            if ((string) $provider['kind'] === 'rfc3161') {
                continue;
            }

            $rows .= '<tr>'
                . '<td>' . self::e((string) $provider['code']) . '</td>'
                . '<td>' . self::e((string) $provider['kind']) . '</td>'
                . '<td>' . self::e(SealLevel::label((string) $provider['level'])) . '</td>'
                . '<td>' . self::e((string) $provider['endpoint']) . '</td>'
                . '<td>' . ($provider['active'] === true ? 'activo' : 'sin activar') . '</td>'
                . '</tr>';

            if ($provider['active'] === true) {
                continue;
            }

            $form .= '<h2>Activar ' . self::e((string) $provider['code']) . '</h2>'
                . '<div class="aviso-irreversible">'
                . '<p><strong>Esto no se puede deshacer.</strong> Al activar este anclaje, la huella SHA-256 '
                . 'de cada marca nueva se enviará desde ese momento a '
                . self::e((string) $provider['endpoint']) . ' y quedará publicada allí para siempre: no se '
                . 'puede borrar, ni despublicar, ni pedir que la olviden. Sólo viaja la huella —<strong>nunca</strong> '
                . 'el contenido del documento, el nombre de la persona ni su código de trabajador—, porque el '
                . 'formato de la prueba no tiene dónde llevarlos. Si más adelante desactiva el anclaje, lo ya '
                . 'publicado sigue publicado.</p>'
                . '<p>' . self::e(SealLevel::statement(SealLevel::PUBLIC_ANCHOR)) . '</p>'
                . '</div>'
                . '<form method="post" action="/admin/anclaje">' . self::csrf($csrf)
                . '<input type="hidden" name="proveedor" value="' . self::e((string) $provider['code']) . '">'
                . '<p><label for="confirmar-' . self::e((string) $provider['code']) . '">'
                . 'Escriba «' . self::e(\OpenClockIn\Seal\ProviderRegistry::ANCHOR_CONFIRMATION) . '» para confirmar</label>'
                . '<input id="confirmar-' . self::e((string) $provider['code']) . '" name="confirmacion" '
                . 'required autocomplete="off" placeholder="' . self::e(\OpenClockIn\Seal\ProviderRegistry::ANCHOR_CONFIRMATION) . '"></p>'
                . '<p><label><input type="checkbox" name="entiendo" value="1" required> '
                . 'Entiendo que la huella quedará publicada y que no se puede deshacer</label></p>'
                . '<button type="submit">Activar anclaje público</button></form>';
        }

        $catalogo = '';
        foreach (SealLevel::catalogue() as $line) {
            $catalogo .= '<li>' . self::e($line) . '</li>';
        }

        $content = '<section><h1>Anclaje público</h1>' . self::aviso($error, $motivo)
            . '<p class="nota">Un anclaje público acredita que el documento existía en un instante y que no ha '
            . 'cambiado desde entonces. No lo emite un prestador de servicios de certificación acreditado, así que '
            . '<strong>no sustituye a la constancia de conservación</strong>: sirve como evidencia adicional y para '
            . 'quien no contrate un PSC, diciendo siempre qué nivel de prueba tiene.</p>'
            . '<h2>Lo que hay hoy</h2>'
            . '<p>Anclajes guardados: <strong>' . (int) $anchors['punches'] . '</strong> marcas con prueba · '
            . '<strong>' . (int) $anchors['confirmed'] . '</strong> confirmadas · '
            . '<strong>' . (int) $anchors['pending'] . '</strong> pendientes de bloque.</p>'
            . ($rows === '' ? '<p>No hay ningún anclaje público registrado.</p>'
                : '<table><thead><tr><th>Código</th><th>Tipo</th><th>Nivel</th><th>Destino</th><th>Estado</th></tr></thead>'
                    . '<tbody>' . $rows . '</tbody></table>')
            . ($form === '' ? '' : $form)
            . '<h2>Los niveles, para que no se confundan</h2><ul>' . $catalogo . '</ul>'
            . '</section>';

        return self::layout('Anclaje público', $content, $actor, $csrf);
    }
    /**
     * El informe de horas del periodo, con sus incidencias.
     *
     * Los números vienen ya calculados del dominio (`Informe`): la plantilla no suma nada y
     * no redondea nada. Y no se inventan textos: dice tiempo trabajado e incidencias, nunca
     * clasifica horas extra (eso es una afirmación jurídica y no es de esta pieza).
     *
     * @param array<string, mixed> $informe
     * @param list<array{code: string, name: string, timezone: string, active: bool}> $centros
     */
    public static function informe(
        Actor $actor,
        array $informe,
        array $centros,
        string $csrf,
        string $centro = '',
        string $trabajador = '',
    ): string {
        $periodo = is_array($informe['periodo'] ?? null) ? $informe['periodo'] : [];
        $desde = (string) ($periodo['desde'] ?? '');
        $hasta = (string) ($periodo['hasta'] ?? '');
        $zona = (string) ($periodo['zona'] ?? '');
        $elegido = (string) ($periodo['preset'] ?? '');
        $totales = is_array($informe['totales'] ?? null) ? $informe['totales'] : [];

        $filtros = ['desde' => $desde, 'hasta' => $hasta, 'centro' => $centro];
        if ($trabajador !== '') {
            $filtros['trabajador'] = $trabajador;
        }

        $presets = '';
        foreach (['semana' => 'Semana', 'quincena' => 'Quincena', 'mes' => 'Mes'] as $clave => $etiqueta) {
            $presets .= ($elegido === $clave ? '<strong>' . self::e($etiqueta) . '</strong>' : '<a href="'
                . self::e(self::urlInforme('/informe', ['periodo' => $clave] + $filtros)) . '">'
                . self::e($etiqueta) . '</a>') . ' · ';
        }

        $opcionesCentro = '<option value="">Todos los centros</option>';
        foreach ($centros as $sitio) {
            $opcionesCentro .= '<option value="' . self::e($sitio['code']) . '"'
                . ($sitio['code'] === $centro ? ' selected' : '') . '>'
                . self::e($sitio['code'] . ' · ' . $sitio['name']) . '</option>';
        }

        $campoTrabajador = '';
        if ($actor->role->mayReadOthersPunches()) {
            $campoTrabajador = '<p><label for="informe-trabajador">Código del trabajador (vacío = todos)</label>'
                . '<input id="informe-trabajador" name="trabajador" value="' . self::e($trabajador)
                . '" placeholder="EMP-001"></p>';
        }

        $content = '<section><h1>Informe de horas</h1>'
            . '<p class="nota">Del <strong>' . self::e($desde) . '</strong> al <strong>' . self::e($hasta)
            . '</strong> · las horas se leen en la zona del centro (' . self::e($zona)
            . ') y se calculan sobre los instantes UTC que guarda el libro.</p>'
            . '<p class="nota">Periodo: ' . rtrim($presets, ' ·') . '</p>'
            . '<form method="get" action="/informe">'
            . '<p><label for="informe-desde">Desde</label>'
            . '<input id="informe-desde" name="desde" type="date" value="' . self::e($desde) . '" required> '
            . '<label for="informe-hasta">Hasta</label>'
            . '<input id="informe-hasta" name="hasta" type="date" value="' . self::e($hasta) . '" required></p>'
            . '<p><label for="informe-centro">Centro de trabajo</label>'
            . '<select id="informe-centro" name="centro">' . $opcionesCentro . '</select></p>'
            . $campoTrabajador
            . '<button type="submit">Ver el periodo</button></form>';

        $trabajadores = is_array($informe['trabajadores'] ?? null) ? $informe['trabajadores'] : [];
        if ($trabajadores === []) {
            $content .= '<p class="nota">No hay marcas que informar en ese periodo con esos filtros.</p>';
        } else {
            $filas = '';
            foreach ($trabajadores as $persona) {
                $filas .= '<tr>'
                    . '<td>' . self::e((string) $persona['codigo']) . '</td>'
                    . '<td>' . self::e((string) $persona['nombre']) . '</td>'
                    . '<td>' . self::e((string) $persona['centros']) . '</td>'
                    . '<td>' . self::e((string) $persona['dias_con_marca']) . '</td>'
                    . '<td>' . self::e((string) $persona['dias_sin_marca']) . '</td>'
                    . '<td>' . self::e((string) $persona['incidencias']) . '</td>'
                    . '<td>' . self::e((string) $persona['hhmm']) . '</td>'
                    . '<td>' . self::e((string) $persona['horas']) . '</td>'
                    . '</tr>';
            }

            $totalTrabajadores = (int) ($totales['trabajadores'] ?? 0);
            $totalDias = (int) ($totales['dias'] ?? 0);

            $content .= '<h2>Resumen del periodo</h2>'
                . '<table><thead><tr><th>Trabajador</th><th>Nombre</th><th>Centro</th>'
                . '<th>Días con marca</th><th>Días sin marca</th><th>Incidencias</th>'
                . '<th>Tiempo trabajado</th><th>Horas</th></tr></thead><tbody>' . $filas . '</tbody></table>'
                . '<p class="nota">' . $totalTrabajadores . ($totalTrabajadores === 1 ? ' trabajador · ' : ' trabajadores · ')
                . $totalDias . ($totalDias === 1 ? ' día de calendario · ' : ' días de calendario · ')
                . self::e(Informe::hhmm((int) ($totales['segundos'] ?? 0))) . ' de tiempo trabajado en total.</p>';

            $content .= '<h2>Día a día</h2>';
            foreach ($trabajadores as $persona) {
                $content .= '<h3>' . self::e((string) $persona['codigo']) . ' · '
                    . self::e((string) $persona['nombre']) . '</h3>'
                    . self::tablaDias($persona['dias']);
            }
        }

        $content .= '<p><a href="' . self::e(self::urlInforme('/informe.csv', $filtros))
            . '">Descargar el CSV del periodo</a> · separador «;», decimales con coma, UTF-8.</p>'
            . '<p><a href="' . self::e(self::urlInforme('/registro.csv', $filtros))
            . '">Documento de la Disposición Cuarta (CSV)</a> · <a href="'
            . self::e(self::urlInforme('/registro.json', $filtros))
            . '">JSON</a> — una fila por marca, con <code>origen_registro</code> '
            . '(<code>en_linea</code> / <code>alternativo</code>) y el desvío de reloj cuando lo hubo.</p>'
            . '<p class="nota">El informe muestra tiempo trabajado e incidencias. No clasifica horas extra. '
            . 'Un día sin marca es un día del calendario sin ninguna marca vigente: la v1 no conoce el '
            . 'calendario laboral de la empresa, así que los descansos también aparecen.</p>'
            . '</section>';

        return self::layout('Informe', $content, $actor, $csrf);
    }

    /**
     * @param list<array<string, mixed>> $dias
     */
    private static function tablaDias(array $dias): string
    {
        $filas = '';
        foreach ($dias as $dia) {
            $incidencias = [];
            foreach (is_array($dia['incidencias'] ?? null) ? $dia['incidencias'] : [] as $incidencia) {
                $etiqueta = Informe::INCIDENCIA_ETIQUETA[$incidencia['tipo']] ?? (string) $incidencia['tipo'];
                $incidencias[] = $etiqueta . ': ' . (string) $incidencia['detalle'];
            }

            $filas .= '<tr>'
                . '<td>' . self::e((string) $dia['dia']) . '</td>'
                . '<td>' . self::e((string) $dia['centros']) . '</td>'
                . '<td>' . self::e((string) ($dia['entrada'] ?? '—')) . '</td>'
                . '<td>' . self::e((string) ($dia['salida'] ?? '—')) . '</td>'
                . '<td>' . self::e((string) $dia['comida_minutos']) . '</td>'
                . '<td>' . self::e((string) $dia['pausa_minutos']) . '</td>'
                . '<td>' . self::e((string) $dia['hhmm']) . '</td>'
                . '<td>' . self::e(implode(' · ', $incidencias)) . '</td>'
                . '</tr>';
        }

        return '<table><thead><tr><th>Día</th><th>Centro</th><th>Entrada</th><th>Salida</th>'
            . '<th>Comida (min)</th><th>Pausa (min)</th><th>Trabajado</th><th>Incidencias</th></tr></thead>'
            . '<tbody>' . $filas . '</tbody></table>';
    }

    /**
     * Une los filtros en una URL, dejando fuera los que van vacíos.
     *
     * @param array<string, string> $filtros
     */
    private static function urlInforme(string $base, array $filtros): string
    {
        $limpios = array_filter($filtros, static fn (string $valor): bool => $valor !== '');

        return $limpios === [] ? $base : $base . '?' . http_build_query($limpios, '', '&', PHP_QUERY_RFC3986);
    }

    public static function message(string $title, string $text): string
    {
        return self::layout($title, '<section class="corta"><h1>' . self::e($title) . '</h1>'
            . '<p>' . self::e($text) . '</p><p><a href="/panel">Volver al panel</a></p></section>', null, '');
    }

    /** @param list<array{uid: string, worker_code: string, kind: string, occurred_at: string, origin: string, sealed: bool}> $punches */
    private static function tablaMarcas(array $punches): string
    {
        if ($punches === []) {
            return '<p class="nota">Todavía no hay marcas.</p>';
        }

        $rows = '';
        foreach ($punches as $punch) {
            $rows .= '<tr>'
                . '<td>' . self::e($punch['occurred_at']) . '</td>'
                . '<td>' . self::e(self::TIPOS[$punch['kind']] ?? $punch['kind']) . '</td>'
                . '<td>' . self::e($punch['worker_code']) . '</td>'
                . '<td>' . self::e(self::origenDeMarca($punch)) . '</td>'
                . '<td>' . self::e(self::nivelDeMarca($punch)) . '</td>'
                . '</tr>';
        }

        return '<table><thead><tr><th>Instante (UTC)</th><th>Marca</th><th>Trabajador</th><th>Origen</th><th>Nivel de prueba</th></tr></thead>'
            . '<tbody>' . $rows . '</tbody></table>';
    }

    /**
     * El origen de una marca en una frase: `terminal · alternativa (+600 s)` cuando se
     * capturó sin red. La hora original no se toca; lo que se añade es la procedencia.
     *
     * @param array<string, mixed> $punch
     */
    private static function origenDeMarca(array $punch): string
    {
        $origen = (string) ($punch['origin'] ?? '');
        if (($punch['alternative'] ?? false) !== true) {
            return $origen;
        }

        $desvio = $punch['clock_offset_seconds'] ?? null;

        return $origen . ' · alternativa'
            . (is_int($desvio) && $desvio !== 0 ? sprintf(' (%+d s de reloj)', $desvio) : '');
    }

    /**
     * Qué nivel de prueba tiene una marca, en una frase corta. **Nunca «sellada» a secas**: un
     * token de un PSC acreditado, un sello de pruebas y un anclaje público en una cadena no
     * acreditan lo mismo, y la pantalla no puede hacerlos parecer iguales.
     *
     * Una marca puede tener varias pruebas (un PSC y un anclaje), así que se listan todas.
     *
     * @param array<string, mixed> $punch
     */
    private static function nivelDeMarca(array $punch): string
    {
        $parts = [];

        $level = $punch['seal_level'] ?? null;
        if (is_string($level) && $level !== '') {
            // Un sello propio se llama por su nombre completo y con lo que **no** es: «sello
            // propio» a secas en una lista se lee como «constancia», y no lo es.
            $parts[] = $level === SealLevel::SELF_SIGNED
                ? SealLevel::SELF_SIGNED_NOTE
                : SealLevel::label($level);
        }

        $anchor = $punch['anchor_state'] ?? null;
        if ($anchor === 'confirmed') {
            $parts[] = SealLevel::label(SealLevel::PUBLIC_ANCHOR) . ' (confirmado)';
        } elseif ($anchor === 'pending') {
            $parts[] = SealLevel::label(SealLevel::PUBLIC_ANCHOR) . ' (pendiente de bloque)';
        }

        return $parts === [] ? 'en cola de sellado' : implode(' · ', $parts);
    }

    private static function aviso(string $error, string $motivo = ''): string
    {
        if ($error === '') {
            return '';
        }

        $mensaje = self::MENSAJES[$error] ?? 'No se completó la operación.';
        if ($error === 'datos' && $motivo !== '') {
            $mensaje .= ' ' . $motivo;
        }

        return '<p class="aviso" role="alert">' . self::e($mensaje) . '</p>';
    }

    private static function csrf(string $token): string
    {
        return '<input type="hidden" name="_csrf" value="' . self::e($token) . '">';
    }

    private static function layout(string $title, string $content, ?Actor $actor, string $csrf): string
    {
        $nav = '';
        if ($actor !== null) {
            $nav = '<nav><strong>' . self::e($actor->code) . '</strong>'
                . ' <span class="rol">' . self::e($actor->role->value) . '</span>'
                . ' <a href="/panel">Panel</a>'
                . ($actor->workerCode === null ? '' : ' <a href="/fichar">Fichar</a>')
                . ' <a href="/marcas">Marcas</a>'
                . ' <a href="/informe">Informe</a>'
                . ($actor->mayCorrectPunches() ? ' <a href="/corregir-marca">Corregir marca</a>' : '')
                . ($actor->canAdminister()
                    ? ' <a href="/admin/trabajadores">Personas</a> <a href="/admin/centros">Centros</a>'
                    : '')
                . '<form method="post" action="/salir" class="enlinea">' . self::csrf($csrf)
                . '<button type="submit">Salir</button></form></nav>';
        }

        return '<!doctype html><html lang="es"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' · OpenClockIn</title>'
            . '<style>' . self::css() . '</style>'
            . '</head><body><header>' . $nav . '</header>'
            . '<main id="principal" tabindex="-1">' . $content . '</main>'
            . self::pie() . '</body></html>';
    }

    /**
     * Pie de página con el enlace al código fuente.
     *
     * AGPL §13: quien usa el programa por red tiene derecho a pedir su código. El enlace va
     * en todas las pantallas que sirve PHP, no sólo en una, porque la obligación es del
     * servicio, no de una ruta. La URL la pone quien instala (`OPENCLOCKIN_SOURCE_URL`): si
     * modificó el programa, tiene que apuntar a su copia.
     */
    private static function pie(): string
    {
        $url = trim((string) getenv('OPENCLOCKIN_SOURCE_URL'));

        if ($url === '') {
            $url = 'https://github.com/Ixaya/openclockin';
        }

        return '<footer class="pie">'
            . '<p>OpenClockIn · AGPL-3.0 · Software libre de Ixaya · Sin un PSC contratado no se emite '
            . 'constancia de tiempo.</p>'
            . '<p><a href="' . self::e($url) . '" rel="noopener noreferrer">Código fuente de esta versión</a>'
            . ' <span class="nota">(AGPL-3.0 §13: puedes pedirlo y modificarlo)</span></p>'
            . '</footer>';
    }

    private static function css(): string
    {
        return 'body{font-family:system-ui,sans-serif;margin:0;line-height:1.5;color:#1b1b1b;background:#fff}'
            . 'header{background:#0f2b46;color:#fff;padding:.6rem 1rem}'
            . 'header a{color:#fff;margin-right:.75rem}header form.enlinea{display:inline;margin:0}'
            . 'nav .rol{opacity:.75;margin-right:1rem}'
            . 'main{padding:1rem;max-width:60rem}'
            . 'label{display:block;font-weight:600;margin-bottom:.25rem}'
            . 'input,select{font:inherit;padding:.4rem;border:1px solid #767676;border-radius:4px;max-width:22rem}'
            . 'button{font:inherit;padding:.45rem .9rem;border:1px solid #0f2b46;background:#0f2b46;color:#fff;border-radius:4px;cursor:pointer}'
            . 'table{border-collapse:collapse;width:100%;margin:.75rem 0}'
            . 'th,td{border-bottom:1px solid #d8d8d8;padding:.4rem;text-align:left;vertical-align:middle}'
            . 'td form{display:inline-block;margin:0 .4rem .2rem 0}'
            . '.nota{color:#4a4a4a;font-size:.9rem}'
            . '.aviso{background:#fdf3d7;border-left:4px solid #b8860b;padding:.6rem .8rem}'
            . '.corta{max-width:28rem}.oculto{position:absolute;left:-9999px}'
            . 'footer.pie{border-top:1px solid #d8d8d8;margin-top:1.5rem;padding:.8rem 1rem;color:#4a4a4a;font-size:.85rem}'
            . 'footer.pie p{margin:0 0 .3rem 0}footer.pie a{color:#0f2b46}';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
