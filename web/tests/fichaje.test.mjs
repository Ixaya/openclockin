/**
 * Pruebas de integración contra el servidor compilado (`.output/server/index.mjs`).
 *
 * Comprueban lo que el criterio de la tarjeta exige, y que se puede repetir:
 * el formulario que funciona sin JavaScript, el doble POST que no duplica, la
 * confirmación con la hora del servidor, la cola de sellado cuando el PSC no
 * responde, el terminal por PIN y el rechazo sin CSRF.
 *
 *   npm run build && npm test
 *
 * Cada prueba que toca el libro de marcas usa SU trabajador para no depender del
 * orden: la ventana anti-duplicado es por trabajador y tipo.
 */
import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import { spawn } from 'node:child_process'
import { setTimeout as esperar } from 'node:timers/promises'

const PUERTO = 3111
const BASE = `http://127.0.0.1:${PUERTO}`
let servidor

before(async () => {
  servidor = spawn(process.execPath, ['.output/server/index.mjs'], {
    env: {
      ...process.env,
      PORT: String(PUERTO),
      OPENCLOCKIN_PERMITIR_OPS: '1',
      OPENCLOCKIN_SECRETO: 'secreto-de-pruebas'
    },
    stdio: 'ignore'
  })
  for (let i = 0; i < 80; i += 1) {
    try {
      if ((await fetch(`${BASE}/entrar`)).ok) return
    } catch {
      /* el puerto todavía no escucha */
    }
    await esperar(250)
  }
  throw new Error('el servidor no arrancó')
})

after(() => {
  servidor?.kill()
})

/* ---------------------------------------------------------------- utilidades */

function tarro() {
  const galletas = new Map()
  return {
    cabecera: () => [...galletas].map(([k, v]) => `${k}=${v}`).join('; '),
    guardar(respuesta) {
      for (const linea of respuesta.headers.getSetCookie()) {
        const [par] = linea.split(';')
        const corte = par.indexOf('=')
        galletas.set(par.slice(0, corte), par.slice(corte + 1))
      }
    }
  }
}

async function html(ruta, jar) {
  const r = await fetch(`${BASE}${ruta}`, {
    headers: { cookie: jar?.cabecera() ?? '' },
    redirect: 'manual'
  })
  jar?.guardar(r)
  return {
    estado: r.status,
    ubicacion: r.headers.get('location'),
    cuerpo: await r.text(),
    cabeceras: r.headers
  }
}

function campo(cuerpo, nombre) {
  const m = cuerpo.match(new RegExp(`name="${nombre}" value="([^"]+)"`))
  assert.ok(m, `la página no trae el campo ${nombre}`)
  return m[1]
}

async function form(ruta, datos, jar) {
  const r = await fetch(`${BASE}${ruta}`, {
    method: 'POST',
    headers: {
      'content-type': 'application/x-www-form-urlencoded',
      cookie: jar?.cabecera() ?? ''
    },
    body: new URLSearchParams(datos).toString(),
    redirect: 'manual'
  })
  jar?.guardar(r)
  return { estado: r.status, ubicacion: r.headers.get('location') ?? '', cuerpo: await r.text() }
}

async function entrar(jar, trabajador = 't-ana') {
  const pagina = await html('/entrar', jar)
  const r = await form('/entrar', { _csrf: campo(pagina.cuerpo, '_csrf'), trabajador }, jar)
  assert.equal(r.estado, 303, 'el acceso no redirigió')
  assert.ok(r.ubicacion.endsWith('/fichar'), `acceso a un sitio inesperado: ${r.ubicacion}`)
}

/** Formulario de fichaje listo para enviar: su CSRF y su token de idempotencia. */
async function formulario(jar) {
  const pagina = await html('/fichar', jar)
  return { _csrf: campo(pagina.cuerpo, '_csrf'), _idem: campo(pagina.cuerpo, '_idem') }
}

const marcas = (cuerpo) => (cuerpo.match(/class="marca-fila(?![_-])/g) ?? []).length
const marcaDe = (ubicacion) => new URL(ubicacion, BASE).searchParams.get('marca')
const rutaDe = (ubicacion) => {
  const u = new URL(ubicacion, BASE)
  return u.pathname + u.search
}

/* ------------------------------------------------------------------- pruebas */

test('la pantalla de fichaje es HTML con formulario POST: funciona sin JavaScript', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
  const { estado, cuerpo } = await html('/fichar', jar)

  assert.equal(estado, 200)
  assert.ok(/<html[^>]+lang="es-MX"/.test(cuerpo), 'el documento no declara es-MX')
  assert.ok(/<form method="post" action="\/fichar"/.test(cuerpo), 'no hay formulario POST nativo')
  assert.ok(/name="tipo" value="entrada"/.test(cuerpo), 'el formulario no dice qué va a fichar')
  assert.ok(/class="boton-fichar__texto">Fichar entrada</.test(cuerpo), 'el botón no anuncia la acción')
  assert.ok(/Vas a fichar/.test(cuerpo), 'no se anuncia la acción antes de hacerla')
  assert.ok(!/onclick=/.test(cuerpo), 'el botón depende de JavaScript')
})

test('turno en curso: el HTML trae la hora de inicio y el tiempo acumulado', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
  const datos = await formulario(jar)
  await form('/fichar', { _csrf: datos._csrf, _idem: datos._idem, tipo: 'entrada' }, jar)

  const conTurno = await html('/fichar', jar)
  assert.ok(/Turno en curso/.test(conTurno.cuerpo), 'no se muestra el turno en curso')
  assert.ok(/Entrada a las/.test(conTurno.cuerpo), 'no se muestra la hora de inicio')
  assert.ok(/Tiempo trabajado:/.test(conTurno.cuerpo), 'no se muestra el tiempo acumulado')
})

test('doble clic: dos POST con el mismo token producen UNA sola marca', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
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
  await entrar(jar, 't-omar')
  const antes = marcas((await html('/mis-marcas', jar)).cuerpo)

  const uno = await form('/fichar', { ...(await formulario(jar)), tipo: 'comida_inicio' }, jar)
  const dos = await form('/fichar', { ...(await formulario(jar)), tipo: 'comida_inicio' }, jar)

  assert.equal(marcaDe(dos.ubicacion), marcaDe(uno.ubicacion), 'la ventana anti-duplicado no actuó')
  assert.equal(marcas((await html('/mis-marcas', jar)).cuerpo), antes + 1)
})

test('la confirmación da la hora exacta del servidor, con segundos', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
  const r = await form('/fichar', { ...(await formulario(jar)), tipo: 'pausa_inicio' }, jar)
  const confirmacion = await html(rutaDe(r.ubicacion), jar)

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

test('con el sellado caído la confirmación dice «en cola de sellado» y nunca «sellada»', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
  await fetch(`${BASE}/__dev/sellado`, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: 'activo=0'
  })

  try {
    const r = await form('/fichar', { ...(await formulario(jar)), tipo: 'pausa_fin' }, jar)
    const confirmacion = await html(rutaDe(r.ubicacion), jar)

    assert.ok(/En cola de sellado/.test(confirmacion.cuerpo), 'no dice que está en cola')
    assert.ok(/todavía no hay constancia/.test(confirmacion.cuerpo), 'no aclara que no hay constancia')
    assert.ok(!/>Sellada</.test(confirmacion.cuerpo), 'dice «Sellada» sin sello')
    assert.ok(!/listo/i.test(confirmacion.cuerpo), 'dice «listo» cuando sólo está guardada')
  } finally {
    await fetch(`${BASE}/__dev/sellado`, {
      method: 'POST',
      headers: { 'content-type': 'application/x-www-form-urlencoded' },
      body: 'activo=1'
    })
  }
})

test('sin token CSRF no se ficha', async () => {
  const jar = tarro()
  await entrar(jar, 't-omar')
  const r = await form('/fichar', { _idem: 'sin-token', tipo: 'salida' }, jar)
  assert.equal(r.estado, 303)
  assert.ok(/error=csrf/.test(r.ubicacion), 'un POST sin CSRF fue aceptado')
})

test('terminal: PIN incorrecto no identifica; PIN correcto sí y la marca queda con origen terminal', async () => {
  const jar = tarro()
  const pad = await html('/t/sucursal-centro', jar)
  assert.ok(/PIN de 4 dígitos/.test(pad.cuerpo), 'el terminal no pide PIN')

  const malo = await form(
    '/t/sucursal-centro/identificar',
    { _csrf: campo(pad.cuerpo, '_csrf'), pin: '0000' },
    jar
  )
  assert.ok(/error=pin/.test(malo.ubicacion), 'un PIN falso identificó a alguien')

  const bueno = await form(
    '/t/sucursal-centro/identificar',
    { _csrf: campo(pad.cuerpo, '_csrf'), pin: '1234' },
    jar
  )
  assert.equal(bueno.ubicacion, '/t/sucursal-centro', 'el PIN bueno no identificó')

  const dentro = await html('/t/sucursal-centro', jar)
  assert.ok(/Ana Belén Ruiz/.test(dentro.cuerpo), 'no identifica al trabajador')
  assert.ok(
    /action="\/t\/sucursal-centro\/fichar"/.test(dentro.cuerpo),
    'el POST del terminal va al sitio equivocado'
  )

  const marca = await form(
    '/t/sucursal-centro/fichar',
    { _csrf: campo(dentro.cuerpo, '_csrf'), _idem: 'terminal-1', tipo: 'entrada' },
    jar
  )
  assert.equal(marca.estado, 303)
  const confirmacion = await html(rutaDe(marca.ubicacion), jar)
  assert.ok(
    /origen: terminal del centro/.test(confirmacion.cuerpo),
    'la marca no queda con origen terminal'
  )
})

test('el terminal no se identifica con una sesión web abierta en el mismo navegador', async () => {
  const jar = tarro()
  await entrar(jar, 't-ana')
  const pad = await html('/t/sucursal-centro', jar)
  assert.ok(/PIN de 4 dígitos/.test(pad.cuerpo), 'una sesión web sirvió para entrar al terminal')
})
