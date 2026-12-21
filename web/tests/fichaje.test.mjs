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
import { ADMIN, CENTRO, CLAVE, PERSONAS, levantar, tarro } from './support/entorno.mjs'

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

test('sin PSC la confirmación dice «Sello de pruebas» y nunca «sellada» ni «listo»', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)
  const respuesta = await form('/fichar', { ...(await formulario(jar)), tipo: 'salida' }, jar)
  const confirmacion = await html(rutaDe(respuesta.ubicacion), jar)

  assert.ok(
    /Sello de pruebas: lo emitió el transporte de pruebas de OpenClockIn, no un prestador de servicios de certificación acreditado/.test(
      confirmacion.cuerpo
    ),
    'la confirmación no dice de dónde salió el sello'
  )
  assert.ok(
    /Acredita que este registro existía en ese instante y no se alteró después; no es una constancia NOM-151\./.test(
      confirmacion.cuerpo
    ),
    'la confirmación no dice qué acredita el sello de pruebas'
  )
  assert.ok(!/>Sellada</.test(confirmacion.cuerpo), 'dice «Sellada» sin PSC contratado')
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

test('el estado que pinta la pantalla es el del API: once claves, sin caché y con su hora', async () => {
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
  assert.equal(cuerpo.modo, 'web')
  assert.equal(cuerpo.sellado.activo, false, 'el API dice que sella sin PSC')
  // La navegación de cliente envuelve esta respuesta en `{ estado }` (app/composables/useEstado.ts):
  // si la ruta se pusiera a envolverla, el `_csrf` de las pantallas volvería a llegar vacío al
  // navegar por un enlace, que es el defecto que dejaba el portal inutilizable sin recargar.
  assert.ok(!('estado' in cuerpo), '/api/estado no debe envolver el estado')
  assert.ok(cuerpo.formulario.csrf.length >= 32, 'el estado no trae `_csrf` para el formulario')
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

test('el aviso de demo viaja en el HTML del servidor de la portada y del terminal', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)

  for (const ruta of ['/', `/t/${CENTRO.codigo}`]) {
    const { estado, cuerpo } = await html(ruta, jar)
    assert.equal(estado, 200, `${ruta} no se sirvió`)

    const avisos = (cuerpo.match(/sello de pruebas/gi) ?? []).length
    assert.ok(avisos >= 1, `${ruta} no trae el aviso de sello de pruebas en el HTML del servidor`)
    assert.ok(
      /Demo pública · datos sintéticos · se reinicia cada día/.test(cuerpo),
      `${ruta} no dice que es un demo con datos sintéticos`
    )
    assert.ok(
      /<meta name="description" content="Demo pública de un reloj checador con sellos de prueba"/.test(
        cuerpo
      ),
      `${ruta} no describe el demo en la metadescripción`
    )
    assert.equal(
      (cuerpo.match(/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/gi) ?? []).length,
      0,
      `${ruta} publica un correo`
    )
    // La banda es lo primero que se puede leer: va antes del `main`.
    const banda = cuerpo.indexOf('banda-demo')
    const principal = cuerpo.indexOf('<main')
    assert.ok(banda > -1 && banda < principal, `${ruta} pinta el aviso después del contenido`)
  }
})

test('la portada del demo contesta 200 sin sesión y lleva al terminal', async () => {
  const jar = tarro()
  const portada = await html('/', jar)
  assert.equal(portada.estado, 200, `la portada contestó ${portada.estado} sin sesión`)
  assert.ok(/Demo pública · datos sintéticos · se reinicia cada día/.test(portada.cuerpo))
  assert.ok(
    /href="\/t\/DEMO-01"/.test(portada.cuerpo),
    'la portada no enlaza al terminal del centro del demo'
  )
  assert.equal(
    (portada.cuerpo.match(/[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}/gi) ?? []).length,
    0,
    'la portada publica un correo'
  )
})

test('el terminal del demo se recorre en dos toques, sin PIN, y la marca lleva sello de pruebas', async () => {
  const jar = tarro()
  const pad = await html(`/t/${CENTRO.codigo}`, jar)
  assert.equal(pad.estado, 200)
  assert.ok(/Entrada rápida de demostración/.test(pad.cuerpo), 'el terminal no ofrece la entrada del demo')
  assert.ok(
    new RegExp(`name="trabajador" value="${PERSONAS[0].codigo}"`).test(pad.cuerpo),
    'la lista corta no trae a la persona de prueba'
  )

  // Toque 1: elegir a la persona de la lista, sin PIN.
  const identificado = await form(
    `/t/${CENTRO.codigo}/demo/identificar`,
    { _csrf: campo(pad.cuerpo, '_csrf'), trabajador: PERSONAS[0].codigo },
    jar
  )
  assert.equal(identificado.estado, 303)
  assert.equal(
    rutaDe(identificado.ubicacion),
    `/t/${CENTRO.codigo}`,
    `la identificación del demo no volvió al terminal: ${identificado.ubicacion}`
  )

  // Toque 2: el botón de fichar de la pantalla del centro.
  const pantalla = await html(`/t/${CENTRO.codigo}`, jar)
  assert.ok(/Demostración\./.test(pantalla.cuerpo), 'no dice que la identificación es del demo')
  assert.ok(
    new RegExp(`action="/t/${CENTRO.codigo}/demo/fichar"`).test(pantalla.cuerpo),
    'el botón de fichar no apunta al demo'
  )
  const respuesta = await form(
    `/t/${CENTRO.codigo}/demo/fichar`,
    {
      _csrf: campo(pantalla.cuerpo, '_csrf'),
      _idem: campo(pantalla.cuerpo, '_idem'),
      tipo: 'entrada'
    },
    jar
  )
  assert.equal(respuesta.estado, 303)
  assert.ok(/marca=/.test(respuesta.ubicacion), `la marca no se creó: ${respuesta.ubicacion}`)
  assert.ok(
    rutaDe(respuesta.ubicacion).startsWith(`/t/${CENTRO.codigo}`),
    `la confirmación se fue a ${respuesta.ubicacion}`
  )

  const confirmacion = await html(rutaDe(respuesta.ubicacion), jar)
  assert.equal(confirmacion.estado, 200)
  assert.ok(/Sello de pruebas/.test(confirmacion.cuerpo), 'la confirmación no dice que el sello es de pruebas')
  assert.ok(!/>Sellada</.test(confirmacion.cuerpo), 'la confirmación dice «Sellada» sin PSC')

  // «Siguiente persona» devuelve el terminal a la lista: la sesión no se queda pegada.
  const salida = await form(
    `/t/${CENTRO.codigo}/demo/salir`,
    { _csrf: campo(confirmacion.cuerpo, '_csrf') },
    jar
  )
  assert.equal(salida.estado, 303)
  const despues = await html(`/t/${CENTRO.codigo}`, jar)
  assert.ok(/Entrada rápida de demostración/.test(despues.cuerpo), 'el terminal no volvió a la lista')
})

test('la entrada del demo no abre sesión de una cuenta que no es de la lista', async () => {
  const jar = tarro()
  const pad = await html(`/t/${CENTRO.codigo}`, jar)
  const csrf = campo(pad.cuerpo, '_csrf')

  // Un código que no es de la lista corta no se reenvía al API.
  const fuera = await form(
    `/t/${CENTRO.codigo}/demo/identificar`,
    { _csrf: csrf, trabajador: 'admin' },
    jar
  )
  assert.ok(/error=demo-lista/.test(fuera.ubicacion), `se aceptó «admin»: ${fuera.ubicacion}`)

  // Un código con la forma correcta pero sin cuenta detrás: lo rechaza el API y se dice.
  const fantasma = await form(
    `/t/${CENTRO.codigo}/demo/identificar`,
    { _csrf: csrf, trabajador: 'EMP-006' },
    jar
  )
  assert.ok(/error=demo-acceso/.test(fantasma.ubicacion), `el API no rechazó: ${fantasma.ubicacion}`)

  const pantalla = await html(`/t/${CENTRO.codigo}?error=demo-acceso`, jar)
  assert.ok(/El API no reconoció esa cuenta del demo/.test(pantalla.cuerpo), 'no se explica el fallo')
  assert.ok(!/Demostración\./.test(pantalla.cuerpo), 'quedó identificado sin sesión')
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
  // La lista corta del demo sí trae nombres, y es a propósito: son seis cuentas sintéticas y
  // públicas del demo, no las personas que conoce el API. Lo que no puede haber es una
  // identificación: ni la del aparato ni la de la lista.
  assert.ok(
    !/identificado en este terminal|Demostración\./.test(aviso.cuerpo),
    'el terminal dio a alguien por identificado'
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

/* ------------------------------------------------- los tres sistemas y el kiosko */

test('la portada es la entrada de los tres sistemas, con nombre, para qué sirven y su enlace', async () => {
  const portada = await html('/', tarro())
  assert.equal(portada.estado, 200, 'la portada no contestó sin sesión')

  // Los tres bloques, cada uno con su nombre visible y su enlace real.
  const bloques = [
    { nombre: 'Kiosko del centro', ruta: '/t/DEMO-01' },
    { nombre: 'Portal del empleado', ruta: '/entrar' },
    { nombre: 'Panel administrativo', ruta: '/admin' }
  ]
  for (const bloque of bloques) {
    assert.ok(portada.cuerpo.includes(bloque.nombre), `la portada no nombra «${bloque.nombre}»`)
    assert.ok(
      portada.cuerpo.includes(`href="${bloque.ruta}"`),
      `la portada no enlaza a ${bloque.ruta}`
    )
  }

  // La navegación plana ya no está: los tres sistemas se eligen aquí, no en la cabecera.
  assert.ok(!/class="barra__nav"/.test(portada.cuerpo), 'la portada conserva la navegación plana')
  for (const enlace of ['>Fichar</a>', '>Mis marcas</a>', '>Panel</a>', '>Entrar</a>']) {
    assert.ok(!portada.cuerpo.includes(enlace), `la portada conserva el enlace ${enlace}`)
  }

  // Sin JavaScript: son enlaces GET, y el aviso de demo sigue siendo lo primero.
  assert.ok(!/onclick=/.test(portada.cuerpo), 'la portada depende de JavaScript')
  assert.ok(
    portada.cuerpo.indexOf('banda-demo') < portada.cuerpo.indexOf('<main'),
    'el aviso de demo no va antes del contenido'
  )
})

test('el kiosko no es una página del sitio: sin cabecera, sin pie y sin enlaces al panel', async () => {
  const kiosko = await html(`/t/${CENTRO.codigo}`, tarro())
  assert.equal(kiosko.estado, 200)

  // Dice cuál es y ofrece la salida discreta, que es lo único que tiene de menú.
  assert.ok(/class="sistema">Kiosko</.test(kiosko.cuerpo), 'el kiosko no se identifica como kiosko')
  assert.ok(kiosko.cuerpo.includes('Salir del kiosko'), 'el kiosko no tiene salida')
  assert.ok(kiosko.cuerpo.includes('href="/"'), 'la salida no vuelve a la portada')

  // En un aparato de pared no existen «Panel» ni «Mis marcas», ni la cabecera ni el pie.
  for (const texto of ['Mis marcas', 'Panel']) {
    assert.equal(
      (kiosko.cuerpo.match(new RegExp(texto, 'g')) ?? []).length,
      0,
      `el kiosko sirve el texto «${texto}», que en la pared no existe`
    )
  }
  assert.ok(!/class="barra__fila"/.test(kiosko.cuerpo), 'el kiosko conserva la cabecera del sitio')
  assert.ok(!/class="pie"/.test(kiosko.cuerpo), 'el kiosko conserva el pie del sitio')

  // El formulario de identificación sigue servido: sin JavaScript se ficha igual.
  assert.ok(/<form[^>]+method="post"/.test(kiosko.cuerpo), 'el kiosko no sirve formulario POST')
  assert.ok(/name="trabajador"/.test(kiosko.cuerpo), 'el kiosko no sirve la lista del demo')
})

test('cada superficie dice cuál es en su cabecera', async () => {
  const jar = tarro()
  await entrar(jar, EMP_2)

  const portal = await html('/fichar', jar)
  assert.match(portal.cuerpo, /class="sistema"[^>]*>[\s\S]{0,80}Portal del empleado/, 'el fichaje no se anuncia como portal del empleado')

  const misMarcas = await html('/mis-marcas', jar)
  assert.match(
    misMarcas.cuerpo,
    /class="sistema"[^>]*>[\s\S]{0,80}Portal del empleado/,
    '/mis-marcas no se anuncia como portal del empleado'
  )
})

/* -------------------------------- el orden de llegada: primero el fichaje, luego el historial */

/**
 * Da de alta una persona nueva por las rutas de administración del propio API, igual que el
 * arnés. Las pruebas que necesitan un día limpio usan su propia persona y no dependen del orden
 * ni de las marcas que haya dejado otra prueba.
 */
async function crearPersona(codigo, pin) {
  const jar = tarro()
  // La puerta de administración vive en el API (esta interfaz no tiene esa pantalla): se entra
  // y se da de alta contra `${entorno.api}`, igual que el arnés.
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
    codigo: ADMIN.codigo,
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

test('la entrada del trabajador lleva a /fichar: se entra a trabajar, no al historial', async () => {
  const { cuerpo } = await html('/entrar', tarro())
  const formularios = cuerpo.split('<form').slice(1)
  const dePersona = formularios.find((f) => f.includes(`name="codigo" value="${PERSONAS[0].codigo}"`))
  const deAdmin = formularios.find((f) => f.includes(`name="codigo" value="${ADMIN.codigo}"`))

  assert.ok(
    dePersona.includes('name="destino" value="/fichar"'),
    'la cuenta de la persona no lleva a su fichaje'
  )
  assert.ok(
    deAdmin.includes('name="destino" value="/admin"'),
    'la cuenta de administración no lleva al panel'
  )

  // El destino de verdad: `POST /entrar` contesta 303 a `/fichar`, no a `/mis-marcas`.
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
    entorno.marcar(codigo, tipo, instante(hora), dia)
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

test('la confirmación trae la hora del servidor, el id del recibo y el sello de pruebas', async () => {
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
  assert.match(cuerpo, /Sello de pruebas/, 'no llama al sello «de pruebas»')
  assert.match(cuerpo, /no es una constancia NOM-151/, 'no dice que no es una constancia NOM-151')
  assert.match(cuerpo, /Ver mi historial/, 'la confirmación no deja el historial a la vista')
  assert.match(cuerpo, /href="\/mis-marcas"/, 'la confirmación no enlaza al historial')
})

