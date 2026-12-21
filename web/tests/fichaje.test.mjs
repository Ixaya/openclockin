/**
 * Pruebas de integración contra la instalación real: PostgreSQL + el API PHP + esta interfaz
 * compilada delante (`.output/server/index.mjs`).
 *
 * No hay adaptador ni datos inventados: el arnés crea una base desechable, migra, da de alta
 * el centro y las personas de prueba por las rutas de administración del propio API, y las
 * pruebas miran el HTML que sirve Nuxt y las filas que PHP escribe en su libro.
 *
 *   npm run build && npm test
 *
 * Requisitos: `php` y `psql` en el PATH y PostgreSQL escuchando (PGHOST/PGPORT/PGUSER).
 * Cada prueba que toca el libro usa SU trabajador para no depender del orden: la ventana
 * anti-duplicado es por trabajador y por tipo.
 */
import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import { execFileSync } from 'node:child_process'
import { CENTRO, CLAVE, PERSONAS, RAIZ, levantar, tarro } from './support/entorno.mjs'

let entorno

before(async () => {
  entorno = await levantar()
})

after(async () => {
  await entorno?.cerrar()
})

/* ---------------------------------------------------------------- utilidades */

async function pedir(ruta, jar, opciones = {}) {
  const respuesta = await fetch(`${entorno.base}${ruta}`, {
    redirect: 'manual',
    ...opciones,
    headers: { ...(opciones.headers || {}), cookie: jar?.cabecera() ?? '' }
  })
  jar?.guardar(respuesta)
  return {
    estado: respuesta.status,
    ubicacion: respuesta.headers.get('location') ?? '',
    cuerpo: await respuesta.text(),
    cabeceras: respuesta.headers
  }
}

const html = (ruta, jar) => pedir(ruta, jar)

const form = (ruta, datos, jar) =>
  pedir(ruta, jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams(datos).toString()
  })

function campo(cuerpo, nombre) {
  const encontrado = cuerpo.match(new RegExp(`name="${nombre}" value="([^"]+)"`))
  assert.ok(encontrado, `la página no trae el campo ${nombre}`)
  return encontrado[1]
}

async function entrar(jar, codigo, clave = CLAVE) {
  const pagina = await html('/entrar', jar)
  const respuesta = await form(
    '/entrar',
    { _csrf: campo(pagina.cuerpo, '_csrf'), codigo, contrasena: clave },
    jar
  )
  assert.equal(respuesta.estado, 303, 'el acceso no redirigió')
  assert.ok(
    respuesta.ubicacion.endsWith('/fichar'),
    `acceso a un sitio inesperado: ${respuesta.ubicacion}`
  )
  return respuesta
}

/** Formulario de fichaje listo para enviar: su CSRF y su token de idempotencia, del API. */
async function formulario(jar) {
  const pagina = await html('/fichar', jar)
  return { _csrf: campo(pagina.cuerpo, '_csrf'), _idem: campo(pagina.cuerpo, '_idem') }
}

const marcas = (cuerpo) => (cuerpo.match(/class="marca-fila(?![_-])/g) ?? []).length
const marcaDe = (ubicacion) => new URL(ubicacion, entorno.base).searchParams.get('marca')
const rutaDe = (ubicacion) => {
  const url = new URL(ubicacion, entorno.base)
  return url.pathname + url.search
}

const EMP_2 = PERSONAS[1].codigo

/* ------------------------------------------------------------------- pruebas */

test('la pantalla de fichaje es HTML con formulario POST: funciona sin JavaScript', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const { estado, cuerpo } = await html('/fichar', jar)

  assert.equal(estado, 200)
  assert.ok(/<html[^>]+lang="es-MX"/.test(cuerpo), 'el documento no declara es-MX')
  assert.ok(/<form method="post" action="\/fichar"/.test(cuerpo), 'no hay formulario POST nativo')
  assert.ok(/name="tipo" value="entrada"/.test(cuerpo), 'el formulario no dice qué va a fichar')
  assert.ok(/class="boton-fichar__texto">Fichar entrada</.test(cuerpo), 'el botón no anuncia la acción')
  assert.ok(/Vas a fichar/.test(cuerpo), 'no se anuncia la acción antes de hacerla')
  assert.ok(!/onclick=/.test(cuerpo), 'el botón depende de JavaScript')
  // El subtítulo del botón no puede prometer el sello antes de pulsar (PSC caído).
  assert.ok(!/se guarda y se sella/.test(cuerpo), 'el botón promete el sello antes de intentarlo')
})

test('turno en curso: el HTML trae la hora de inicio y el tiempo del turno', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const datos = await formulario(jar)
  await form('/fichar', { _csrf: datos._csrf, _idem: datos._idem, tipo: 'entrada' }, jar)

  const conTurno = await html('/fichar', jar)
  assert.ok(/Cómo vas/.test(conTurno.cuerpo), 'no se anuncia «cómo vas»')
  assert.ok(/En este turno/.test(conTurno.cuerpo), 'no se muestra el tiempo del turno')
  assert.ok(/Entrada a las/.test(conTurno.cuerpo), 'no se muestra la hora de inicio')
  assert.ok(/Acumulado hoy/.test(conTurno.cuerpo), 'no se muestra el tiempo acumulado del día')
})

test('doble clic: dos POST con el mismo token producen UNA sola marca', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const antes = marcas((await html('/mis-marcas', jar)).cuerpo)

  const datos = { ...(await formulario(jar)), tipo: 'salida' }
  const primero = await form('/fichar', datos, jar)
  const segundo = await form('/fichar', datos, jar)

  assert.equal(primero.estado, 303, 'el primer POST no redirigió')
  assert.equal(segundo.estado, 303, 'el segundo POST no redirigió')
  assert.ok(marcaDe(primero.ubicacion), `la primera respuesta no lleva marca: ${primero.ubicacion}`)
  assert.equal(
    marcaDe(segundo.ubicacion),
    marcaDe(primero.ubicacion),
    'el segundo POST creó otra marca'
  )
  assert.ok(/duplicada=1/.test(segundo.ubicacion), 'la segunda respuesta no se marca como duplicada')

  const despues = marcas((await html('/mis-marcas', jar)).cuerpo)
  assert.equal(despues, antes + 1, `el doble envío creó ${despues - antes} marcas`)

  const confirmacion = await html(rutaDe(segundo.ubicacion), jar)
  assert.ok(/ya estaba registrada/.test(confirmacion.cuerpo), 'la confirmación no avisa del duplicado')

  console.log(`    POST 1 → 303 ${rutaDe(primero.ubicacion)}`)
  console.log(`    POST 2 → 303 ${rutaDe(segundo.ubicacion)}`)
  console.log(`    marcas del periodo: antes=${antes} después=${despues}`)
})

test('dos POST con tokens distintos y el mismo tipo dentro de 60 s tampoco duplican', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const antes = marcas((await html('/mis-marcas', jar)).cuerpo)

  const uno = await form('/fichar', { ...(await formulario(jar)), tipo: 'comida_inicio' }, jar)
  const dos = await form('/fichar', { ...(await formulario(jar)), tipo: 'comida_inicio' }, jar)

  assert.equal(marcaDe(dos.ubicacion), marcaDe(uno.ubicacion), 'la ventana anti-duplicado no actuó')
  assert.equal(marcas((await html('/mis-marcas', jar)).cuerpo), antes + 1)
})

test('la confirmación da la hora exacta del servidor, con segundos', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const respuesta = await form('/fichar', { ...(await formulario(jar)), tipo: 'pausa_inicio' }, jar)
  const confirmacion = await html(rutaDe(respuesta.ubicacion), jar)

  const iso = confirmacion.cuerpo.match(/<time datetime="([^"]+)">\s*(\d{2}:\d{2}:\d{2})/)
  assert.ok(iso, 'la confirmación no trae <time> con hora y segundos')
  const cabecera = new Date(confirmacion.cabeceras.get('x-hora-del-servidor')).getTime()
  assert.ok(
    Math.abs(new Date(iso[1]).getTime() - cabecera) < 10_000,
    'la hora mostrada no es la del servidor'
  )
  console.log(
    `    x-hora-del-servidor ${confirmacion.cabeceras.get('x-hora-del-servidor')} → ${iso[2]}`
  )
})

test('un formulario que miente sobre la hora no cambia el instante guardado', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const antes = Date.now()
  const respuesta = await form(
    '/fichar',
    {
      ...(await formulario(jar)),
      tipo: 'pausa_fin',
      occurred_at: '2000-01-01T00:00:00.000000Z',
      servidorUtc: '2000-01-01T00:00:00.000000Z',
      shift_date: '2000-01-01'
    },
    jar
  )
  const confirmacion = await html(rutaDe(respuesta.ubicacion), jar)
  const iso = confirmacion.cuerpo.match(/<time datetime="([^"]+)">/)
  assert.ok(iso, 'la confirmación no trae la hora de la marca')
  const guardado = new Date(iso[1]).getTime()
  assert.ok(
    Math.abs(guardado - antes) < 30_000,
    `la marca se guardó con la hora del formulario: ${iso[1]}`
  )
})

test('sin sellado no hay constancia: la confirmación dice «en cola de sellado» y nunca «sellada»', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const respuesta = await form('/fichar', { ...(await formulario(jar)), tipo: 'salida' }, jar)
  const confirmacion = await html(rutaDe(respuesta.ubicacion), jar)

  assert.ok(/En cola de sellado/.test(confirmacion.cuerpo), 'no dice que está en cola')
  assert.ok(/todavía no hay constancia/.test(confirmacion.cuerpo), 'no aclara que no hay constancia')
  assert.ok(!/>Sellada</.test(confirmacion.cuerpo), 'dice «Sellada» sin sello')
  assert.ok(!/listo/i.test(confirmacion.cuerpo), 'dice «listo» cuando sólo está guardada')
})

test('sin token CSRF no se ficha', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const respuesta = await form('/fichar', { _idem: 'sin-token', tipo: 'salida' }, jar)
  assert.equal(respuesta.estado, 303)
  assert.ok(/error=csrf/.test(respuesta.ubicacion), 'un POST sin CSRF fue aceptado')
})

test('sin sesión, el fichaje manda a entrar', async () => {
  const jar = tarro()
  const pagina = await html('/fichar', jar)
  assert.equal(pagina.estado, 302, 'la pantalla de fichaje se sirvió sin sesión')
  assert.ok(/\/entrar\?motivo=sesion/.test(pagina.ubicacion), `mandó a ${pagina.ubicacion}`)
})

test('un admin que abre el fichaje ve su aviso, no «tu sesión terminó»', async () => {
  // G10: con sesión de administración viva, /fichar mandaba a /entrar?motivo=sesion y la
  // pantalla decía «Tu sesión terminó». La cuenta no ficha, pero la sesión está abierta.
  const jar = tarro()
  await entrar(jar, 'admin')

  const pagina = await html('/fichar', jar)

  assert.equal(pagina.estado, 200, `contestó ${pagina.estado} → ${pagina.ubicacion}`)
  assert.equal(pagina.ubicacion, '', 'no debe redirigir a entrar')
  assert.ok(/Esta cuenta no ficha/.test(pagina.cuerpo), 'no avisa de que la cuenta no ficha')
  assert.ok(/administración/.test(pagina.cuerpo), 'no explica por qué')
  assert.ok(!/Tu sesión terminó/.test(pagina.cuerpo), 'acusa a la sesión de algo que no pasó')
})

test('credenciales incorrectas no abren sesión y se dice por qué', async () => {
  const jar = tarro()
  const pagina = await html('/entrar', jar)
  const respuesta = await form(
    '/entrar',
    { _csrf: campo(pagina.cuerpo, '_csrf'), codigo: EMP_2, contrasena: 'no-es-esta' },
    jar
  )
  assert.ok(/error=credenciales/.test(respuesta.ubicacion), `el API no rechazó: ${respuesta.ubicacion}`)

  const aviso = await html(rutaDe(respuesta.ubicacion), jar)
  assert.ok(/no son correctos/.test(aviso.cuerpo), 'la pantalla no explica el rechazo')
  const fichar = await html('/fichar', jar)
  assert.equal(fichar.estado, 302, 'una contraseña falsa abrió sesión')
})

test('el estado que pinta la pantalla es el del API: claves del contrato, sin caché y con su hora', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const respuesta = await html('/api/estado', jar)
  const cuerpo = JSON.parse(respuesta.cuerpo)

  assert.equal(respuesta.estado, 200)
  assert.equal(respuesta.cabeceras.get('cache-control'), 'no-store')
  assert.match(respuesta.cabeceras.get('x-hora-del-servidor') ?? '', /^\d{4}-\d{2}-\d{2}T[\d:.]+Z$/)
  assert.deepEqual(Object.keys(cuerpo).sort(), [
    'acciones',
    'centro',
    'confirmacion',
    'cuenta',
    'formulario',
    'modo',
    'periodo',
    'sellado',
    'servidor',
    'trabajador',
    'turno',
    'ultima'
  ])
  assert.equal(cuerpo.trabajador.id, EMP_2)
  assert.deepEqual(cuerpo.cuenta, { codigo: EMP_2, rol: 'worker' })
  assert.equal(cuerpo.modo, 'web')
  assert.equal(cuerpo.sellado.activo, false, 'el API dice que sella sin PSC')
})

test('ninguna pantalla dice una frase prohibida de §6.2', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const paginas = ['/entrar', '/fichar', '/mis-marcas', `/t/${CENTRO.codigo}`]
  const prohibidas =
    /cumple[^.<]{0,20}nom-?151|certificad[oa][^.<]{0,20}nom-?151|prueba plena|valor legal|valor probatorio|\bfirma\b|stps|imss|no se puede[n]? alterar/i

  for (const ruta of paginas) {
    const { cuerpo } = await html(ruta, jar)
    const encontrada = cuerpo.match(prohibidas)
    assert.equal(encontrada, null, `${ruta} dice «${encontrada?.[0]}»`)
  }
})

test('los datos de ejemplo son identidades de prueba: ni nombres plausibles ni correos', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const paginas = ['/entrar', '/fichar', '/mis-marcas', `/t/${CENTRO.codigo}`]

  for (const ruta of paginas) {
    const { cuerpo } = await html(ruta, jar)
    assert.ok(!/Ana Belén|Omar Cano/.test(cuerpo), `${ruta} conserva un nombre de ejemplo viejo`)
    assert.equal(
      cuerpo.match(/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/gi),
      null,
      `${ruta} publica un correo`
    )
  }

  const fichar = await html('/fichar', jar)
  assert.ok(/Trabajador de Prueba/.test(fichar.cuerpo), 'no se identifica a la persona de prueba')
})

test('el terminal no identifica a nadie mientras el API no sirva esa ruta', async () => {
  const jar = tarro()
  const pad = await html(`/t/${CENTRO.codigo}`, jar)
  assert.equal(pad.estado, 200)
  assert.ok(new RegExp(CENTRO.nombre).test(pad.cuerpo), 'el terminal no muestra el centro del API')
  assert.ok(/PIN de 4 dígitos/.test(pad.cuerpo), 'el terminal no pide PIN')
  assert.ok(!/identificado en este terminal/.test(pad.cuerpo), 'el terminal da a alguien por identificado')

  const identificacion = await form(
    `/t/${CENTRO.codigo}/identificar`,
    { _csrf: campo(pad.cuerpo, '_csrf'), pin: PERSONAS[0].pin },
    jar
  )
  assert.equal(identificacion.estado, 303)
  assert.ok(
    /error=terminal/.test(identificacion.ubicacion),
    `el terminal fingió identificar: ${identificacion.ubicacion}`
  )

  const aviso = await html(`/t/${CENTRO.codigo}?error=terminal`, jar)
  assert.ok(
    /todavía no sirve la identificación del terminal/.test(aviso.cuerpo),
    'no se explica el motivo'
  )
  assert.ok(
    !/Trabajadora de Prueba|Trabajador de Prueba/.test(aviso.cuerpo),
    'el terminal filtró una persona'
  )
})

test('el terminal no se identifica con una sesión web abierta en el mismo navegador', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const pad = await html(`/t/${CENTRO.codigo}`, jar)
  assert.ok(/PIN de 4 dígitos/.test(pad.cuerpo), 'una sesión web sirvió para entrar al terminal')
  assert.ok(!/identificado en este terminal/.test(pad.cuerpo), 'el terminal usó la sesión web')
})

test('cerrar sesión la cierra de verdad: después no se puede fichar', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const datos = await formulario(jar)
  const salida = await form('/salir', { _csrf: datos._csrf }, jar)
  assert.equal(salida.estado, 303)
  assert.ok(/\/entrar/.test(salida.ubicacion), `la salida mandó a ${salida.ubicacion}`)

  const despues = await html('/fichar', jar)
  assert.equal(despues.estado, 302, 'la sesión seguía abierta después de salir')
})

/* -------------------------------- el orden de llegada: primero el fichaje, luego el historial */

/** La cuenta de administración que siembra el arnés de esta rama. */
const ADMIN = 'admin'

/**
 * Da de alta una persona nueva por las rutas de administración del propio API, igual que el
 * arnés. Las pruebas que necesitan un día limpio usan su propia persona y no dependen del orden
 * ni de las marcas que haya dejado otra prueba.
 */
async function crearPersona(codigo, pin) {
  const jar = tarro()
  const pedirApi = async (ruta, opciones = {}) => {
    const respuesta = await fetch(`${entorno.api}${ruta}`, {
      redirect: 'manual',
      ...opciones,
      headers: { ...(opciones.headers || {}), cookie: jar.cabecera() }
    })
    jar.guardar(respuesta)
    return respuesta
  }
  const csrfDe = async (ruta) => {
    const cuerpo = await (await pedirApi(ruta)).text()
    const encontrado = cuerpo.match(/name="_csrf" value="([^"]+)"/)
    assert.ok(encontrado, `el API no sirve ${ruta} con su _csrf`)
    return encontrado[1]
  }
  const enviar = (ruta, datos) =>
    pedirApi(ruta, {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(datos).toString()
    })

  await enviar('/entrar', {
    _csrf: await csrfDe('/entrar'),
    codigo: ADMIN,
    contrasena: CLAVE
  })
  const alta = await enviar('/admin/trabajadores', {
    _csrf: await csrfDe('/admin/trabajadores'),
    codigo,
    nombre: `Trabajadora de Prueba ${codigo.slice(-3)}`,
    acceso: codigo,
    rol: 'worker',
    contrasena: CLAVE,
    pin
  })
  const ubicacion = alta.headers.get('location') ?? ''
  assert.ok(ubicacion.includes('error=alta'), `no se dio de alta ${codigo}: ${ubicacion}`)
}

/** Hoy en la zona del centro y el desfase de esa zona, de `Intl` y no escrito a mano. */
function hoyDelCentro() {
  const ahora = new Date()
  const dia = new Intl.DateTimeFormat('en-CA', { timeZone: CENTRO.zona }).format(ahora)
  const nombre = new Intl.DateTimeFormat('en-US', {
    timeZone: CENTRO.zona,
    timeZoneName: 'longOffset'
  })
    .formatToParts(ahora)
    .find((parte) => parte.type === 'timeZoneName').value
  return { dia, desfase: nombre.replace('GMT', '') }
}

/**
 * Una marca en el instante que se diga, por el mismo camino que un fichaje de verdad
 * (`Ledger::appendPunch`, con su documento canónico y su hash). El reloj de PostgreSQL no se
 * puede mover desde una prueba, y para comprobar el acumulado de un día hace falta un día.
 */
function marcar(worker, tipo, instante, dia) {
  const codigo = [
    `require '${RAIZ}/vendor/autoload.php';`,
    '$pdo = OpenClockIn\\Db::fromEnv();',
    '(new OpenClockIn\\Ledger($pdo))->appendPunch(new OpenClockIn\\PunchRecord(',
    `  OpenClockIn\\Uuid::v4(), ${JSON.stringify(worker)}, ${JSON.stringify(CENTRO.codigo)},`,
    `  ${JSON.stringify(dia)}, ${JSON.stringify(tipo)},`,
    `  new DateTimeImmutable(${JSON.stringify(instante)}), 'web'`,
    '));'
  ].join('\n')
  const anfitrion = process.env.PGHOST || '127.0.0.1'
  const puerto = process.env.PGPORT || '5432'
  const usuario = process.env.PGUSER || ''
  execFileSync(process.env.OPENCLOCKIN_PHP || 'php', ['-r', codigo], {
    cwd: RAIZ,
    env: {
      ...process.env,
      PGHOST: anfitrion,
      PGPORT: puerto,
      PGUSER: usuario,
      DATABASE_URL: `postgres://${usuario ? `${usuario}@` : ''}${anfitrion}:${puerto}/${entorno.baseDatos}`
    }
  })
}

test('entrar lleva a /fichar: se entra a trabajar, no al historial', async () => {
  const jar = tarro()
  const pagina = await html('/entrar', jar)
  const respuesta = await form(
    '/entrar',
    { _csrf: campo(pagina.cuerpo, '_csrf'), codigo: PERSONAS[0].codigo, contrasena: CLAVE },
    jar
  )
  assert.equal(respuesta.estado, 303)
  assert.equal(respuesta.ubicacion, '/fichar', `la persona aterrizó en ${respuesta.ubicacion}`)
})

test('/fichar contesta «cómo vas» sin un clic: sin turno, trabajando desde y en comida desde', async () => {
  const codigo = 'EMP-904'
  await crearPersona(codigo, '1357')
  const jar = tarro()
  await entrar(jar, codigo)

  const sinTurno = await html('/fichar', jar)
  assert.match(sinTurno.cuerpo, /Sin turno/, 'no dice que no hay turno abierto')
  assert.match(sinTurno.cuerpo, /Acumulado hoy[\s\S]{0,80}0 min 00 s/, 'no dice el acumulado del día')
  assert.match(sinTurno.cuerpo, /Ver mi historial/, 'no hay enlace al historial')
  assert.match(sinTurno.cuerpo, /href="\/mis-marcas"/, 'el enlace al historial no lleva a /mis-marcas')

  const entrada = await formulario(jar)
  await form('/fichar', { _csrf: entrada._csrf, _idem: entrada._idem, tipo: 'entrada' }, jar)

  const trabajando = await html('/fichar', jar)
  assert.match(trabajando.cuerpo, /Trabajando desde las \d{2}:\d{2}/, 'no dice desde qué hora trabaja')
  assert.match(trabajando.cuerpo, /En este turno/, 'no dice cuánto lleva el turno')
  assert.match(trabajando.cuerpo, /Entrada a las/, 'no dice la hora de entrada')
  assert.match(trabajando.cuerpo, /Acumulado hoy/, 'no dice el acumulado del día')
  assert.match(trabajando.cuerpo, /Ver mi historial/, 'con el turno abierto desaparece el historial')

  const comida = await formulario(jar)
  await form('/fichar', { _csrf: comida._csrf, _idem: comida._idem, tipo: 'comida_inicio' }, jar)

  const enComida = await html('/fichar', jar)
  assert.match(enComida.cuerpo, /En comida desde las \d{2}:\d{2}/, 'no dice desde qué hora está en comida')
  assert.match(enComida.cuerpo, /Acumulado hoy/, 'en comida desaparece el acumulado')
})

test('el acumulado de hoy suma los tramos del día, sin clasificar nada', async () => {
  const codigo = 'EMP-905'
  await crearPersona(codigo, '2469')

  const { dia, desfase } = hoyDelCentro()
  const instante = (hora) => `${dia}T${hora}:00.000${desfase}`
  // Un día cerrado y conocido: 09:00–13:00 y 14:00–18:00, con la comida en medio.
  for (const [tipo, hora] of [
    ['in', '09:00'],
    ['meal_start', '13:00'],
    ['meal_end', '14:00'],
    ['out', '18:00']
  ]) {
    marcar(codigo, tipo, instante(hora), dia)
  }

  const jar = tarro()
  await entrar(jar, codigo)
  const { cuerpo } = await html('/fichar', jar)

  assert.match(
    cuerpo,
    /Acumulado hoy<\/span>[\s\S]{0,80}8 h 00 min/,
    'el acumulado de hoy no es la suma de los tramos (09–13 y 14–18 son ocho horas)'
  )
  assert.match(cuerpo, /Sin turno/, 'el último tramo está cerrado: no hay turno abierto')
})

test('la confirmación trae la hora del servidor, el id del recibo y el sello sin adornos', async () => {
  const codigo = 'EMP-906'
  await crearPersona(codigo, '4680')
  const jar = tarro()
  await entrar(jar, codigo)

  const datos = await formulario(jar)
  const respuesta = await form('/fichar', { ...datos, tipo: 'entrada' }, jar)
  assert.equal(respuesta.estado, 303, `no se fichó: ${respuesta.estado}`)
  const id = marcaDe(respuesta.ubicacion)
  assert.ok(id, `la marca no se creó: ${respuesta.ubicacion}`)

  const { cuerpo } = await html(rutaDe(respuesta.ubicacion), jar)
  assert.match(cuerpo, /Hora del servidor/, 'la confirmación no dice que la hora es del servidor')
  assert.match(cuerpo, /Id del recibo/, 'la confirmación no da el id del recibo')
  assert.ok(cuerpo.includes(id), 'el id del recibo no es el de la marca')
  // Sin PSC no hay sello: la etiqueta no puede decir «Sellada» y sí que no hay constancia.
  assert.match(cuerpo, /En cola de sellado/, 'el sello no dice que está en cola')
  assert.doesNotMatch(cuerpo, />Sellada</, 'el sello dice «Sellada» sin PSC')
  assert.match(cuerpo, /no se emite constancia de tiempo/, 'no dice que sin PSC no hay constancia')
  assert.match(cuerpo, /Ver mi historial/, 'la confirmación no deja el historial a la vista')
  assert.match(cuerpo, /href="\/mis-marcas"/, 'la confirmación no enlaza al historial')
})
