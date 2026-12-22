/**
 * Levanta una instalación real para probar la interfaz: PostgreSQL desechable, el API PHP
 * (el producto) y esta interfaz compilada delante.
 *
 * No hay dobles ni simulaciones: lo que la suite comprueba es el HTML que sirve Nuxt contra
 * las filas que escribe PHP en su libro.
 *
 *   php y psql tienen que estar en el PATH, y PostgreSQL escuchando.
 *   PGHOST, PGPORT y PGUSER dicen dónde (por defecto 127.0.0.1:5432 y el usuario actual).
 *
 * Variables:
 *   OPENCLOCKIN_PHP     binario de PHP (por defecto `php`)
 *   OPENCLOCKIN_NUXT_PORT / OPENCLOCKIN_PHP_PORT  puertos fijos, si hacen falta
 */
import { execFileSync, spawn } from 'node:child_process'
import { existsSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import path from 'node:path'
import { setTimeout as esperar } from 'node:timers/promises'

export const RAIZ = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '../../..')
export const WEB = path.join(RAIZ, 'web')

const PHP = process.env.OPENCLOCKIN_PHP || 'php'
const PGHOST = process.env.PGHOST || '127.0.0.1'
const PGPORT = process.env.PGPORT || '5432'
const PGUSER = process.env.PGUSER || ''

/** Credenciales de prueba: no son de nadie y no salen de aquí. */
export const CLAVE = 'clave-de-pruebas-larga'
export const PERSONAS = [
  { codigo: 'EMP-001', nombre: 'Trabajadora de Prueba', pin: '1234', clave: CLAVE },
  { codigo: 'EMP-002', nombre: 'Trabajador de Prueba', pin: '2468', clave: CLAVE }
]
/**
 * La cuenta de administración del arnés tiene el mismo código que la que siembra el demo
 * (`bin/seed-demo` la crea sin persona enlazada): así la pantalla de entrada del demo, que
 * escribe esas credenciales, se puede recorrer de verdad contra esta instalación.
 */
export const ADMIN = { codigo: 'admin-demo', nombre: 'Administración de Prueba', clave: CLAVE }
export const CENTRO = { codigo: 'CDMX-01', nombre: 'Sucursal Centro', zona: 'America/Mexico_City' }

function ejecutar(orden, argumentos, opciones) {
  return execFileSync(orden, argumentos, {
    encoding: 'utf8',
    stdio: ['ignore', 'pipe', 'pipe'],
    ...opciones
  })
}

/** Tarro de galletas mínimo para recorrer el flujo como lo haría un navegador. */
export function tarro() {
  const galletas = new Map()
  return {
    cabecera: () => [...galletas].map(([k, v]) => `${k}=${v}`).join('; '),
    guardar(respuesta) {
      for (const linea of respuesta.headers.getSetCookie()) {
        const [par] = linea.split(';')
        const corte = par.indexOf('=')
        galletas.set(par.slice(0, corte), par.slice(corte + 1))
      }
    },
    valor: (nombre) => galletas.get(nombre)
  }
}

export async function esperarPuerto(url, intentos = 120) {
  for (let i = 0; i < intentos; i += 1) {
    try {
      await fetch(url, { redirect: 'manual' })
      return
    } catch {
      /* todavía no escucha */
    }
    await esperar(250)
  }
  throw new Error(`no arrancó: ${url}`)
}

function puertoLibre(desde) {
  return desde + (process.pid % 40)
}

/**
 * Levanta SÓLO la interfaz compilada (Nuxt), sin PostgreSQL ni el API PHP.
 *
 * Es para lo que se decide en el HTML de la cáscara —la franja del marco, el separador, el pie
 * con el enlace de la AGPL—, que el servidor renderiza aunque el API no conteste. Lo que
 * dependa del libro o de la sesión tiene que usar `levantar()`.
 *
 * Precondición: `npm run build` en `web/` (lanza el `.output/server/index.mjs` ya construido).
 * `entorno` son variables extra para el proceso de Nuxt (por ejemplo, reapuntar una clave
 * pública). Devuelve `{ base, cerrar }`.
 */
export async function levantarInterfaz({ puerto, entorno: extra = {} } = {}) {
  if (!existsSync(path.join(WEB, '.output/server/index.mjs'))) {
    throw new Error('falta el build de la interfaz: `npm run build` en web/ antes de esta suite')
  }

  const puertoNuxt = Number(puerto || process.env.OPENCLOCKIN_NUXT_PORT || puertoLibre(3131))
  const base = `http://127.0.0.1:${puertoNuxt}`
  const nuxt = spawn(process.execPath, ['.output/server/index.mjs'], {
    cwd: WEB,
    env: { ...process.env, ...extra, PORT: String(puertoNuxt) },
    stdio: 'ignore'
  })

  let cerrado = false
  const cerrar = () => {
    if (cerrado) return
    cerrado = true
    nuxt.kill()
  }

  try {
    // La portada no consulta el API: si contesta, el servidor está en pie.
    await esperarPuerto(`${base}/`)
  } catch (fallo) {
    cerrar()
    throw fallo
  }

  return { base, cerrar }
}

/**
 * Deja el entorno en pie. Devuelve las piezas para cerrarlo y para saber dónde está cada
 * cosa: `base` es la interfaz, `api` el API PHP.
 */
export async function levantar() {
  const baseDatos = `oc_web_${Date.now().toString(36)}_${process.pid}`
  const entorno = {
    ...process.env,
    PGHOST,
    PGPORT,
    PGUSER,
    DATABASE_URL: `postgres://${PGUSER ? `${PGUSER}@` : ''}${PGHOST}:${PGPORT}/${baseDatos}`
  }

  const conexion = ['-h', PGHOST, '-p', PGPORT, ...(PGUSER ? ['-U', PGUSER] : [])]
  ejecutar('createdb', [...conexion, baseDatos], { env: entorno })

  const cerrar = []
  const limpiar = async () => {
    for (const cerrarUno of cerrar.reverse()) {
      try {
        cerrarUno()
      } catch {
        /* ya estaba cerrado */
      }
    }
    try {
      ejecutar('dropdb', ['--force', ...conexion, baseDatos], { env: entorno })
    } catch {
      /* la base ya no estaba */
    }
  }

  try {
    ejecutar(PHP, ['bin/migrate', 'up'], { cwd: RAIZ, env: entorno })
    ejecutar(PHP, ['bin/seed-admin', `--code=${ADMIN.codigo}`, `--name=${ADMIN.nombre}`], {
      cwd: RAIZ,
      env: { ...entorno, OPENCLOCKIN_ADMIN_PASSWORD: CLAVE }
    })

    // --- API PHP -----------------------------------------------------------
    const puertoPhp = Number(process.env.OPENCLOCKIN_PHP_PORT || puertoLibre(8099))
    const api = `http://127.0.0.1:${puertoPhp}`
    const php = spawn(PHP, ['-S', `127.0.0.1:${puertoPhp}`, '-t', 'public', 'public/index.php'], {
      cwd: RAIZ,
      env: entorno,
      stdio: 'ignore'
    })
    cerrar.push(() => php.kill())
    await esperarPuerto(`${api}/salud`)

    // --- datos por las rutas de administración del propio API --------------
    const jar = tarro()
    const solicitar = async (ruta, opciones = {}) => {
      const respuesta = await fetch(`${api}${ruta}`, {
        redirect: 'manual',
        ...opciones,
        headers: { ...(opciones.headers || {}), cookie: jar.cabecera() }
      })
      jar.guardar(respuesta)
      return respuesta
    }
    const formulario = async (ruta, datos) => {
      const respuesta = await solicitar(ruta, {
        method: 'POST',
        headers: { 'content-type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams(datos).toString()
      })
      return { estado: respuesta.status, ubicacion: respuesta.headers.get('location') ?? '' }
    }
    const csrfDe = async (ruta) => {
      const html = await (await solicitar(ruta)).text()
      const encontrado = html.match(/name="_csrf" value="([^"]+)"/)
      if (!encontrado) throw new Error(`la página ${ruta} no trae _csrf`)
      return encontrado[1]
    }

    const entrada = await formulario('/entrar', {
      _csrf: await csrfDe('/entrar'),
      codigo: ADMIN.codigo,
      contrasena: CLAVE
    })
    if (!entrada.ubicacion.includes('/panel')) {
      throw new Error(`el administrador no entró: ${entrada.ubicacion}`)
    }

    const altaCentro = await formulario('/admin/centros', {
      _csrf: await csrfDe('/admin/centros'),
      codigo: CENTRO.codigo,
      nombre: CENTRO.nombre,
      zona: CENTRO.zona
    })
    if (!altaCentro.ubicacion.includes('error=alta')) {
      throw new Error(`no se creó el centro: ${altaCentro.ubicacion}`)
    }

    for (const persona of PERSONAS) {
      const alta = await formulario('/admin/trabajadores', {
        _csrf: await csrfDe('/admin/trabajadores'),
        codigo: persona.codigo,
        nombre: persona.nombre,
        acceso: persona.codigo,
        rol: 'worker',
        contrasena: persona.clave,
        pin: persona.pin
      })
      if (!alta.ubicacion.includes('error=alta')) {
        throw new Error(`no se creó ${persona.codigo}: ${alta.ubicacion}`)
      }
    }

    // --- una marca en el instante que se diga, por el mismo camino que un fichaje -----
    //
    // La usa la prueba del informe: para comprobar que la pantalla enseña «9:00» hace falta un
    // día que dure nueve horas, y el reloj de PostgreSQL no se puede mover desde una prueba de
    // integración. No es un doble: la marca entra por `Ledger::appendPunch`, con su documento
    // canónico y su hash, igual que las demás.
    const marcar = (worker, tipo, instante, dia, centro = CENTRO.codigo) => {
      const codigo = [
        `require '${RAIZ}/vendor/autoload.php';`,
        '$pdo = OpenClockIn\\Db::fromEnv();',
        '(new OpenClockIn\\Ledger($pdo))->appendPunch(new OpenClockIn\\PunchRecord(',
        `  OpenClockIn\\Uuid::v4(), ${JSON.stringify(worker)}, ${JSON.stringify(centro)},`,
        `  ${JSON.stringify(dia)}, ${JSON.stringify(tipo)},`,
        `  new DateTimeImmutable(${JSON.stringify(instante)}), 'web'`,
        '));'
      ].join('\n')

      ejecutar(PHP, ['-r', codigo], { cwd: RAIZ, env: entorno })
    }

    // --- la interfaz compilada ---------------------------------------------
    const puertoNuxt = Number(process.env.OPENCLOCKIN_NUXT_PORT || puertoLibre(3111))
    const base = `http://127.0.0.1:${puertoNuxt}`
    const nuxt = spawn(process.execPath, ['.output/server/index.mjs'], {
      cwd: WEB,
      env: {
        ...process.env,
        PORT: String(puertoNuxt),
        OPENCLOCKIN_API_PHP: api,
        // La contraseña pública del demo: la lee la pantalla de entrada para escribir las
        // cuentas de demostración, la misma con la que se siembra en el arnés.
        OPENCLOCKIN_DEMO_PASSWORD: CLAVE
      },
      stdio: 'ignore'
    })
    cerrar.push(() => nuxt.kill())
    await esperarPuerto(`${base}/entrar`)

    return { base, api, baseDatos, marcar, cerrar: limpiar }
  } catch (fallo) {
    await limpiar()
    throw fallo
  }
}
