/**
 * El portal administrativo, de punta a punta y contra la instalación real: PostgreSQL, el API
 * PHP y esta interfaz compilada delante.
 *
 * No hay dobles: lo que se mira es el HTML que sirve Nuxt, que a su vez pinta lo que el API
 * contestó, que a su vez sale del libro que escribe PHP. Las credenciales del portal no las
 * escribe el navegador: el servidor de la interfaz entra con la cuenta de administración de la
 * instalación (en el demo, `admin-demo`), que es la única identidad que el producto sabe emitir.
 *
 * Los números están escritos a mano: de 09:00 a 18:00 hay nueve horas, y un día con entrada y
 * sin salida suma cero. Si la pantalla empieza a decir otra cosa, la prueba se pone roja.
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

/** Entra como una de las personas de prueba, con la sesión del API. */
async function entrar(jar, codigo) {
  const pagina = await pedir('/entrar', jar)
  const respuesta = await pedir('/entrar', jar, {
    method: 'POST',
    headers: { 'content-type': 'application/x-www-form-urlencoded' },
    body: new URLSearchParams({
      _csrf: campo(pagina.cuerpo, '_csrf'),
      codigo,
      contrasena: CLAVE
    }).toString()
  })
  assert.equal(respuesta.estado, 303, `el acceso de ${codigo} no redirigió`)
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

/* --------------------------------------------------------------- las pantallas */

test('el panel enseña a los trabajadores de la base, y a nadie inventado', async () => {
  const { estado, cuerpo } = await pedir('/admin')

  assert.equal(estado, 200)
  assert.match(cuerpo, /Panel administrativo/)
  for (const persona of PERSONAS) {
    assert.ok(cuerpo.includes(persona.nombre), `falta ${persona.nombre}`)
    assert.ok(cuerpo.includes(persona.codigo), `falta el código ${persona.codigo}`)
  }
  assert.match(cuerpo, /Sin turno/, 'sin marcas hoy está fuera de turno')
  assert.doesNotMatch(cuerpo, /[\w.+-]+@[\w-]+\.[a-z]{2,}/i, 'el panel no publica ningún correo')
  assert.doesNotMatch(cuerpo, PROHIBIDAS)
  assert.match(cuerpo, /name="robots" content="noindex/, 'el portal no se indexa')
})

test('la marca recién fichada aparece en los turnos del día con su estado de sello', async () => {
  const jar = tarro()
  await entrar(jar, PERSONAS[0].codigo)
  const confirmacion = await fichar(jar, 'entrada')
  assert.match(confirmacion, /marca=/, 'la confirmación no trae la marca')

  const turnos = await pedir('/admin/turnos')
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

  const panel = await pedir('/admin')
  assert.match(panel.cuerpo, /En turno/, 'el panel dice que esa persona está en turno')
})

test('el informe del día cuenta las marcas de hoy sin inventarse la jornada', async () => {
  const hoy = new Intl.DateTimeFormat('en-CA', {
    timeZone: CENTRO.zona,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).format(new Date())

  const { estado, cuerpo } = await pedir(`/admin/informe?desde=${hoy}&hasta=${hoy}`)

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

  const { estado, cuerpo } = await pedir('/admin/informe?desde=2026-12-01&hasta=2026-12-01')

  assert.equal(estado, 200)
  assert.match(cuerpo, />9:00</, '09:00 a 18:00 son nueve horas')
  assert.match(cuerpo, />09:00</, 'la entrada se lee en la zona del centro')
  assert.match(cuerpo, />18:00</, 'y la salida también')
  assert.match(cuerpo, /9 h|9,00/, 'las horas del periodo se enseñan con su decimal')
})

test('el CSV del periodo se descarga con el formato declarado', async () => {
  const { estado, tipo, disposicion, cuerpo } = await pedir(
    '/admin/informe.csv?desde=2026-12-01&hasta=2026-12-01'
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
  for (const ruta of ['/admin', '/admin/turnos', '/admin/informe']) {
    const { estado, cuerpo } = await pedir(ruta)
    assert.equal(estado, 200, `${ruta} no contestó 200`)
    assert.ok(cuerpo.includes(PERSONAS[0].nombre), `${ruta} no trae los nombres en el HTML servido`)
    assert.doesNotMatch(cuerpo, PROHIBIDAS, `${ruta} dice algo que el demo no puede decir`)
  }
})
