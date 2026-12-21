/**
 * El portal administrativo y el portal del empleado, de punta a punta y contra la instalación
 * real: PostgreSQL, el API PHP y esta interfaz compilada delante.
 *
 * No hay dobles: lo que se mira es el HTML que sirve Nuxt, que a su vez pinta lo que el API
 * contestó, que a su vez sale del libro que escribe PHP. Y lo primero que se mide es la
 * **puerta**: sin sesión no se ve el panel (`303` al formulario, con el destino de vuelta), un
 * trabajador no lo abre (`403`) y quien administra sí. La sesión es la del navegador —la
 * cookie que emite el API—, no una cuenta de servicio: si el servidor de la interfaz se
 * identificara por su cuenta, estas pruebas verían `200` sin cookie y el defecto volvería.
 *
 * Los números están escritos a mano: de 09:00 a 18:00 hay nueve horas, y un día con entrada y
 * sin salida suma cero. Si la pantalla empieza a decir otra cosa, la prueba se pone roja.
 */
import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { ADMIN, CENTRO, CLAVE, PERSONAS, WEB, esperarPuerto, levantar, tarro } from './support/entorno.mjs'

let entorno

before(async () => {
  entorno = await levantar()
})

after(async () => {
  await entorno?.cerrar()
})

/** Las frases que el demo no puede decir (DEMO-EN-LINEA-V1.md §5). */
const PROHIBIDAS = /cumple NOM-151|certificado NOM-151|valor legal|prueba plena|firma electrónica avanzada/i

async function pedir(ruta, jar, opciones = {}) {
  const respuesta = await fetch(`${entorno.base}${ruta}`, {
    redirect: 'manual',
    ...opciones,
    headers: { ...(opciones.headers || {}), cookie: jar?.cabecera() ?? '' }
  })
  jar?.guardar(respuesta)
  // Se leen los bytes y se decodifican sin tocar el BOM: `text()` se lo come, y el CSV del
  // informe empieza justo por ahí.
  const bytes = new Uint8Array(await respuesta.arrayBuffer())
  return {
    estado: respuesta.status,
    ubicacion: respuesta.headers.get('location') ?? '',
    tipo: respuesta.headers.get('content-type') ?? '',
    disposicion: respuesta.headers.get('content-disposition') ?? '',
    bytes,
    cuerpo: new TextDecoder('utf-8', { ignoreBOM: true }).decode(bytes)
  }
}

const campo = (cuerpo, nombre) => {
  const encontrado = cuerpo.match(new RegExp(`name="${nombre}" value="([^"]+)"`))
  assert.ok(encontrado, `la página no trae el campo ${nombre}`)
  return encontrado[1]
}

/** Las marcas que se ven en una pantalla, contadas por su clase. */
const marcas = (cuerpo) => (cuerpo.match(/class="marca-fila(?![_-])/g) ?? []).length

/** Entra con una cuenta por el formulario del producto, con la sesión del API. */
async function entrar(jar, codigo, destino = '') {
  const pagina = await pedir(destino ? `/entrar?destino=${destino}` : '/entrar', jar)
  const respuesta = await pedir('/entrar', jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      _csrf: campo(pagina.cuerpo, '_csrf'),
      codigo,
      contrasena: CLAVE,
      ...(destino ? { destino } : {})
    }).toString()
  })
  assert.equal(respuesta.estado, 303, `el acceso de ${codigo} no redirigió`)
  return respuesta
}

/** Ficha por el formulario del producto, sin JavaScript de por medio. */
async function fichar(jar, tipo = 'entrada') {
  const pagina = await pedir('/fichar', jar)
  const respuesta = await pedir('/fichar', jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      _csrf: campo(pagina.cuerpo, '_csrf'),
      _idem: `idem-admin-${tipo}-${Date.now()}`,
      tipo
    }).toString()
  })
  assert.equal(respuesta.estado, 303, `el fichaje de ${tipo} no redirigió: ${respuesta.ubicacion}`)

  return respuesta.ubicacion
}

/* ------------------------------------------------------------------- la puerta */

test('sin sesión, el panel y el portal del empleado mandan a entrar con el destino', async () => {
  const superficies = ['/admin', '/admin/turnos', '/admin/informe', '/mis-marcas']

  for (const ruta of superficies) {
    const { estado, ubicacion, cuerpo } = await pedir(ruta)
    assert.equal(estado, 303, `${ruta} contestó ${estado} sin sesión: tiene que cerrar la puerta`)
    assert.equal(ubicacion, `/entrar?destino=${ruta}`, `${ruta} no manda a entrar con su destino`)
    assert.ok(
      !cuerpo.includes(PERSONAS[0].nombre),
      `${ruta} sirvió datos de trabajadores sin sesión`
    )
  }
})

test('el API contesta 401 sin sesión: la puerta no es sólo de la interfaz', async () => {
  const { estado, cuerpo } = await pedir('/api/admin/portal')

  assert.equal(estado, 401, 'el portal del API tiene que exigir sesión')
  assert.match(cuerpo, /sesi[oó]n/i, 'el API dice que falta la sesión')
  assert.ok(!cuerpo.includes(PERSONAS[0].nombre), 'el 401 no trae la lista de trabajadores')
})

test('un trabajador no abre el panel: 403, no una lista con nombres', async () => {
  const jar = tarro()
  await entrar(jar, PERSONAS[0].codigo)

  const panel = await pedir('/admin', jar)
  assert.equal(panel.estado, 403, `el panel contestó ${panel.estado} a un trabajador`)
  assert.ok(!panel.cuerpo.includes(PERSONAS[1].nombre), 'el 403 no publica a nadie')

  const turnos = await pedir('/admin/turnos', jar)
  assert.equal(turnos.estado, 403, 'los turnos tampoco se abren a un trabajador')

  const api = await pedir('/api/admin/portal', jar)
  assert.equal(api.estado, 403, 'y el API lo dice igual: 403, no 200 con la lista')
})

test('el destino de la entrada no es un redirector abierto', async () => {
  const jar = tarro()
  const pagina = await pedir('/entrar', jar)
  const respuesta = await pedir('/entrar', jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      _csrf: campo(pagina.cuerpo, '_csrf'),
      codigo: PERSONAS[0].codigo,
      contrasena: CLAVE,
      destino: 'https://ejemplo.invalid/robar'
    }).toString()
  })

  assert.equal(respuesta.estado, 303)
  assert.equal(respuesta.ubicacion, '/fichar', 'un destino de fuera se ignora')
})

/* ------------------------------------------------- la entrada y las cuentas del demo */

test('la entrada escribe las cuentas de demostración y entra en un clic', async () => {
  const jar = tarro()
  const pagina = await pedir('/entrar', jar)

  assert.equal(pagina.estado, 200)
  assert.ok(
    (pagina.cuerpo.match(/cuentas de demostración/g) ?? []).length >= 1,
    'la pantalla de entrada no dice que son cuentas de demostración'
  )
  assert.ok(pagina.cuerpo.includes(CLAVE), 'la contraseña del demo no se ve en la pantalla')
  assert.ok(pagina.cuerpo.includes(ADMIN.codigo), 'falta la cuenta de administración')
  assert.ok(pagina.cuerpo.includes(PERSONAS[0].codigo), 'falta la cuenta de trabajador')

  // El clic: el formulario de la cuenta de administración ya viene con código y contraseña.
  const acceso = await pedir('/entrar', jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      _csrf: campo(pagina.cuerpo, '_csrf'),
      codigo: ADMIN.codigo,
      contrasena: CLAVE,
      destino: '/admin'
    }).toString()
  })

  assert.equal(acceso.estado, 303)
  assert.equal(acceso.ubicacion, '/admin', 'después de entrar se vuelve a la pantalla pedida')

  const panel = await pedir('/admin', jar)
  assert.equal(panel.estado, 200, 'con la cuenta de administración el panel se abre')
})

test('cada cuenta de demostración entra donde le toca: la persona a fichar y la administración al panel', async () => {
  // Decisión del dueño (21-dic-2026): quien entra a trabajar aterriza en su pantalla de fichaje
  // —«cómo vas»— y el historial queda detrás de un enlace. La cuenta de administración sigue
  // cayendo en el panel: si las dos cayeran en el mismo sitio, una de las dos sobra.
  for (const { codigo, destino } of [
    { codigo: ADMIN.codigo, destino: '/admin' },
    { codigo: PERSONAS[0].codigo, destino: '/fichar' }
  ]) {
    const jar = tarro()
    const pagina = await pedir('/entrar', jar)
    const suyo = pagina.cuerpo
      .split('<form')
      .slice(1)
      .find((formulario) => formulario.includes(`name="codigo" value="${codigo}"`))
    assert.ok(suyo, `la pantalla de entrada no ofrece la cuenta ${codigo}`)
    assert.ok(
      suyo.includes(`name="destino" value="${destino}"`),
      `el formulario de ${codigo} no lleva a ${destino}`
    )

    const acceso = await pedir('/entrar', jar, {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        _csrf: campo(suyo, '_csrf'),
        codigo: campo(suyo, 'codigo'),
        contrasena: campo(suyo, 'contrasena'),
        destino: campo(suyo, 'destino')
      }).toString()
    })

    assert.equal(acceso.estado, 303)
    assert.equal(acceso.ubicacion, destino, `${codigo} aterrizó en ${acceso.ubicacion}`)

    const pantalla = await pedir(destino, jar)
    assert.equal(pantalla.estado, 200, `${destino} no se abrió con ${codigo}`)
  }

  // La puerta manda con destino: la cuenta de administración vuelve a la pantalla pedida y la
  // de la persona, si pidió su historial, vuelve a él; sin destino pedido no se queda en el
  // panel, que sería un 403 con una sesión recién abierta.
  const conDestino = await pedir('/entrar?destino=/admin/turnos', tarro())
  const formularios = conDestino.cuerpo.split('<form').slice(1)
  const deAdmin = formularios.find((f) => f.includes(`name="codigo" value="${ADMIN.codigo}"`))
  const dePersona = formularios.find((f) => f.includes(`name="codigo" value="${PERSONAS[0].codigo}"`))
  assert.ok(deAdmin.includes('name="destino" value="/admin/turnos"'), 'la puerta no se respeta')
  assert.ok(
    dePersona.includes('name="destino" value="/fichar"'),
    'la cuenta de la persona aterrizaría fuera de su sistema'
  )
})

/* ------------------------------------------------------------------- las pantallas */

test('el panel enseña a los trabajadores de la base, y a nadie inventado', async () => {
  const jar = tarro()
  await entrar(jar, ADMIN.codigo)

  const { estado, cuerpo } = await pedir('/admin', jar)

  assert.equal(estado, 200)
  assert.match(cuerpo, /Panel administrativo/)
  // El panel dice cuál de los tres sistemas es, en su cabecera: no se confunde con el kiosko.
  assert.match(
    cuerpo,
    /class="sistema"[^>]*>[\s\S]{0,80}Administración/,
    'el panel no se anuncia como Administración'
  )
  assert.doesNotMatch(cuerpo, /class="sistema"[^>]*>[\s\S]{0,80}Kiosko/, 'el panel se anuncia como kiosko')
  for (const persona of PERSONAS) {
    assert.ok(cuerpo.includes(persona.nombre), `falta ${persona.nombre}`)
    assert.ok(cuerpo.includes(persona.codigo), `falta el código ${persona.codigo}`)
  }
  assert.match(cuerpo, /Sin turno/, 'sin marcas hoy está fuera de turno')
  assert.doesNotMatch(cuerpo, /[\w.+-]+@[\w-]+\.[a-z]{2,}/i, 'el panel no publica ningún correo')
  assert.doesNotMatch(cuerpo, PROHIBIDAS)
  assert.match(cuerpo, /name="robots" content="noindex/, 'el portal no se indexa')
})

test('/mis-marcas con sesión enseña sólo las marcas de esa persona', async () => {
  const jar = tarro()
  await entrar(jar, PERSONAS[0].codigo)
  await fichar(jar, 'entrada')

  const { estado, cuerpo } = await pedir('/mis-marcas', jar)

  assert.equal(estado, 200)
  assert.ok(cuerpo.includes(PERSONAS[0].nombre), 'el portal no dice de quién es')
  assert.ok(marcas(cuerpo) >= 1, 'la marca recién fichada no aparece en el portal')
  assert.ok(
    !cuerpo.includes(PERSONAS[1].nombre),
    'el portal del empleado no puede enseñar a otra persona'
  )
})

test('la marca recién fichada aparece en los turnos del día con su estado de sello', async () => {
  const jar = tarro()
  await entrar(jar, PERSONAS[0].codigo)
  const confirmacion = await fichar(jar, 'entrada')
  assert.match(confirmacion, /marca=/, 'la confirmación no trae la marca')

  const admin = tarro()
  await entrar(admin, ADMIN.codigo)

  const turnos = await pedir('/admin/turnos', admin)
  assert.equal(turnos.estado, 200)
  assert.match(turnos.cuerpo, /En curso/, 'la entrada sin salida es un turno en curso')
  assert.match(turnos.cuerpo, /Entrada/, 'la marca del día se lista con su etiqueta')
  assert.match(
    turnos.cuerpo,
    /Sello de pruebas|En cola de sellado/,
    'la marca dice cómo va su sello, sin prometer NOM-151'
  )
  assert.match(turnos.cuerpo, /Sin salida|sin salida/, 'una entrada sin salida se dice, no se rellena')
  assert.doesNotMatch(turnos.cuerpo, PROHIBIDAS)

  const panel = await pedir('/admin', admin)
  assert.match(panel.cuerpo, /En turno/, 'el panel dice que esa persona está en turno')
})

test('el informe del día cuenta las marcas de hoy sin inventarse la jornada', async () => {
  const hoy = new Intl.DateTimeFormat('en-CA', {
    timeZone: CENTRO.zona,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).format(new Date())

  const jar = tarro()
  await entrar(jar, ADMIN.codigo)

  const { estado, cuerpo } = await pedir(`/admin/informe?desde=${hoy}&hasta=${hoy}`, jar)

  assert.equal(estado, 200)
  assert.ok(cuerpo.includes(hoy), 'el rango que se está viendo está escrito en la pantalla')
  assert.match(cuerpo, /Entrada|entrada/, 'el día de hoy sale con su entrada')
  // La persona que fichó arriba tiene entrada y no salida: es una incidencia, no 8 horas.
  assert.match(cuerpo, /jornada incompleta/, 'sin salida es una incidencia declarada')
  assert.doesNotMatch(cuerpo, PROHIBIDAS)
})

test('las horas de un día con marcas conocidas son las que se dicen a mano', async () => {
  // 09:00 a 18:00 en el centro (America/Mexico_City, UTC−6 en diciembre) ⇒ nueve horas.
  entorno.marcar(PERSONAS[1].codigo, 'in', '2026-12-01T15:00:00Z', '2026-12-01')
  entorno.marcar(PERSONAS[1].codigo, 'out', '2026-12-02T00:00:00Z', '2026-12-01')

  const jar = tarro()
  await entrar(jar, ADMIN.codigo)

  const { estado, cuerpo } = await pedir('/admin/informe?desde=2026-12-01&hasta=2026-12-01', jar)

  assert.equal(estado, 200)
  assert.match(cuerpo, />9:00</, '09:00 a 18:00 son nueve horas')
  assert.match(cuerpo, />09:00</, 'la entrada se lee en la zona del centro')
  assert.match(cuerpo, />18:00</, 'y la salida también')
  assert.match(cuerpo, /9 h|9,00/, 'las horas del periodo se enseñan con su decimal')
})

test('el CSV del periodo se descarga con el formato declarado, y no sin permiso', async () => {
  const anonimo = await pedir('/admin/informe.csv?desde=2026-12-01&hasta=2026-12-01')
  assert.equal(anonimo.estado, 303, 'el CSV tampoco se descarga sin sesión')

  const trabajador = tarro()
  await entrar(trabajador, PERSONAS[1].codigo)
  const ajeno = await pedir('/admin/informe.csv?desde=2026-12-01&hasta=2026-12-01', trabajador)
  assert.equal(ajeno.estado, 403, `el CSV contestó ${ajeno.estado} a un trabajador`)

  const jar = tarro()
  await entrar(jar, ADMIN.codigo)
  const { estado, tipo, disposicion, cuerpo } = await pedir(
    '/admin/informe.csv?desde=2026-12-01&hasta=2026-12-01',
    jar
  )

  assert.equal(estado, 200)
  assert.match(tipo, /text\/csv/)
  assert.match(disposicion, /informe-/)
  assert.ok(cuerpo.startsWith('\uFEFF'), 'el CSV va en UTF-8 con BOM')
  assert.match(cuerpo, /;/, 'el separador es el punto y coma')
  assert.match(cuerpo, /9,00/, 'los decimales van con coma')
})

test('el portal no se sirve con JavaScript: todo lo que se lee está en el HTML', async () => {
  // Lo que se pide aquí es HTML sin ejecutar nada: si el nombre de una persona y su estado
  // están en el cuerpo, la pantalla se lee con el JavaScript desactivado.
  const jar = tarro()
  await entrar(jar, ADMIN.codigo)

  for (const ruta of ['/admin', '/admin/turnos', '/admin/informe']) {
    const { estado, cuerpo } = await pedir(ruta, jar)
    assert.equal(estado, 200, `${ruta} no contestó 200`)
    assert.ok(cuerpo.includes(PERSONAS[0].nombre), `${ruta} no trae los nombres en el HTML servido`)
    assert.doesNotMatch(cuerpo, PROHIBIDAS, `${ruta} dice algo que el demo no puede decir`)
  }
})

/* -------------------------------------- la pantalla de error no es un callejón sin salida */

test('si el API no contesta, el panel no se queda sin puerta: trae el enlace a /entrar', async () => {
  // La puerta del servidor sólo corta con un `401`. Cuando el API no está no hay sesión que
  // abrir, así que la pantalla se queda diciendo el problema — y tiene que ofrecer la entrada:
  // quien mira el demo no tiene a quién «avisar». Se levanta la misma interfaz apuntando a un
  // puerto muerto: no es un doble del API, es el API que no está.
  const puerto = 3200 + (process.pid % 40)
  const interfaz = spawn(process.execPath, ['.output/server/index.mjs'], {
    cwd: WEB,
    env: { ...process.env, PORT: String(puerto), OPENCLOCKIN_API_PHP: 'http://127.0.0.1:9' },
    stdio: 'ignore'
  })

  try {
    const base = `http://127.0.0.1:${puerto}`
    await esperarPuerto(`${base}/entrar`)

    for (const ruta of ['/admin', '/admin/turnos', '/admin/informe']) {
      const respuesta = await fetch(`${base}${ruta}`, { redirect: 'manual' })
      const cuerpo = await respuesta.text()
      assert.equal(respuesta.status, 200, `${ruta} contestó ${respuesta.status} con el API caído`)
      assert.ok(
        cuerpo.includes(`href="/entrar?destino=${ruta}"`),
        `${ruta} no ofrece la puerta cuando el API no contesta`
      )
    }
  } finally {
    interfaz.kill()
  }
})
