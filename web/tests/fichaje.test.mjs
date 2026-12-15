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
import { CENTRO, CLAVE, PERSONAS, levantar, tarro } from './support/entorno.mjs'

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

test('turno en curso: el HTML trae la hora de inicio y el tiempo acumulado', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const datos = await formulario(jar)
  await form('/fichar', { _csrf: datos._csrf, _idem: datos._idem, tipo: 'entrada' }, jar)

  const conTurno = await html('/fichar', jar)
  assert.ok(/Turno en curso/.test(conTurno.cuerpo), 'no se muestra el turno en curso')
  assert.ok(/Entrada a las/.test(conTurno.cuerpo), 'no se muestra la hora de inicio')
  assert.ok(/Tiempo trabajado:/.test(conTurno.cuerpo), 'no se muestra el tiempo acumulado')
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
