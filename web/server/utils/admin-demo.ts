/**
 * La identidad del portal administrativo del demo.
 *
 * El demo es público y su panel también: la decisión es del dueño y está en
 * `DEMO-EN-LINEA-V1.md` §1 (`/admin`, `/admin/turnos`, `/admin/informe` se enseñan sin pedir
 * cuenta). La forma de conseguirlo sin inventar una identidad en esta capa es la misma que ya
 * usa el terminal (`t/[centro].vue`): **el API abre la sesión**. Aquí se entra con la cuenta
 * de demostración que siembra `bin/seed-demo` (`admin-demo`, sin persona enlazada) y su
 * contraseña pública, y lo que se guarda en memoria es la cookie que emitió el API, no un
 * usuario inventado por Nuxt.
 *
 * Lo que esta capa **no** hace: no decide la hora, no lee PostgreSQL, no filtra datos por su
 * cuenta y no reescribe lo que el API contestó. Sólo abre sesión y reenvía.
 *
 * Si el API no tiene esa cuenta, no se disimula: se devuelve el problema y las pantallas dicen
 * que no hay identidad de administrador en esta instalación.
 */
import { ApiPhpError, basePhp } from './api-php'
import { claveDemo } from './demo'

/** La cuenta que siembra el demo. `bin/seed-demo` la crea sin persona enlazada. */
const CODIGO_POR_DEFECTO = 'admin-demo'

/** Espera de cada petición al API: un panel que no contesta no puede colgar la pantalla. */
const ESPERA_MS = 5_000

/** La cookie del API, en memoria del proceso. Dura lo que la sesión que representa. */
let sesion: string | null = null

export function codigoAdmin(): string {
  const puesto = (process.env.OPENCLOCKIN_ADMIN_CODIGO ?? '').trim()
  return puesto === '' ? CODIGO_POR_DEFECTO : puesto
}

/**
 * La contraseña de esa cuenta. Por omisión, la pública del demo (`OPENCLOCKIN_DEMO_PASSWORD`),
 * que es la misma con la que se siembra; `OPENCLOCKIN_ADMIN_PASSWORD` la puede separar.
 */
export function claveAdmin(): string {
  const puesta = (process.env.OPENCLOCKIN_ADMIN_PASSWORD ?? '').trim()
  return puesta === '' ? claveDemo() : puesta
}

export interface RespuestaAdmin {
  estado: number
  /** El cuerpo como texto, con el BOM intacto si el API lo puso (`ignoreBOM`). */
  cuerpo: string
  /** Los bytes exactos: la descarga en CSV se reenvía tal cual, sin recodificar. */
  bytes: Uint8Array
  tipo: string
  /** `content-disposition`, para la descarga del CSV. */
  disposicion: string | null
  /** La hora del servidor que acompañó a la respuesta, si la hubo. */
  horaDelServidor: string | null
}

/**
 * Una petición al API con la sesión de administración del demo.
 *
 * Si el API dice que la sesión ya no vale (`303`, que es lo que contesta a una ruta con sesión
 * cuando la cookie caducó), se entra de nuevo **una vez** y se repite. Un bucle aquí escondería
 * una contraseña cambiada detrás de un error de red.
 */
export async function pedirComoAdmin(ruta: string, acepta = 'application/json'): Promise<RespuestaAdmin> {
  const primera = await conSesion(ruta, acepta)
  // `303` es lo que contesta el API a una ruta con sesión cuando la cookie caducó. `401` es
  // lo que contesta cuando la sesión ya no existe: el reinicio diario de datos hace
  // `DROP SCHEMA`, y con el esquema se va la tabla `session`. Los dos casos se tratan igual
  // —entrar una vez más y repetir—, o el panel se queda en 401 hasta reiniciar el proceso.
  if (primera.estado !== 303 && primera.estado !== 401) return primera

  sesion = null
  return conSesion(ruta, acepta)
}

async function conSesion(ruta: string, acepta: string): Promise<RespuestaAdmin> {
  const cookie = sesion ?? (await entrar())

  const respuesta = await fetch(`${basePhp()}${ruta}`, {
    headers: { accept: acepta, cookie },
    redirect: 'manual',
    signal: AbortSignal.timeout(ESPERA_MS)
  }).catch((causa: unknown) => {
    throw new ApiPhpError(0, `no se pudo hablar con el API: ${(causa as Error).message}`)
  })

  const bytes = new Uint8Array(await respuesta.arrayBuffer())

  return {
    estado: respuesta.status,
    bytes,
    // Sin `ignoreBOM` el BOM del CSV se pierde al decodificar, y una hoja de cálculo en
    // español deja de reconocer el UTF-8. Se lee como bytes y se decodifica sin tocarlo.
    cuerpo: new TextDecoder('utf-8', { ignoreBOM: true }).decode(bytes),
    tipo: respuesta.headers.get('content-type') ?? '',
    disposicion: respuesta.headers.get('content-disposition'),
    horaDelServidor: respuesta.headers.get('x-hora-del-servidor')
  }
}

/** Abre la sesión de administración del demo en el API y se queda con su cookie. */
async function entrar(): Promise<string> {
  // El `_csrf` pertenece a una sesión, así que primero se pide el formulario —que emite una
  // sesión anónima— y después se entra con esa misma cookie, igual que un navegador.
  const formulario = await fetch(`${basePhp()}/entrar`, {
    headers: { accept: 'text/html' },
    redirect: 'manual',
    signal: AbortSignal.timeout(ESPERA_MS)
  }).catch((causa: unknown) => {
    throw new ApiPhpError(0, `no se pudo hablar con el API: ${(causa as Error).message}`)
  })

  const anonima = formulario.headers
    .getSetCookie()
    .map((linea) => linea.split(';')[0] as string)
    .find((galleta) => galleta.startsWith('oci_sesion='))
  const csrf = /name="_csrf" value="([^"]+)"/.exec(await formulario.text())?.[1]

  if (!anonima || !csrf) {
    throw new ApiPhpError(formulario.status, 'el API no sirvió el formulario de entrada de la administración')
  }

  const cuerpo = new URLSearchParams({
    _csrf: csrf,
    codigo: codigoAdmin(),
    contrasena: claveAdmin()
  })

  const respuesta = await fetch(`${basePhp()}/entrar`, {
    method: 'POST',
    headers: {
      'content-type': 'application/x-www-form-urlencoded',
      accept: 'text/html',
      cookie: anonima
    },
    body: cuerpo.toString(),
    redirect: 'manual',
    signal: AbortSignal.timeout(ESPERA_MS)
  }).catch((causa: unknown) => {
    throw new ApiPhpError(0, `no se pudo hablar con el API: ${(causa as Error).message}`)
  })

  const destino = new URL(respuesta.headers.get('location') ?? '', 'http://api.invalid')

  // El API contesta a `/panel` cuando abrió sesión y a `/entrar?error=…` cuando no. Cualquier
  // otra cosa no es una sesión: se dice qué pasó, con el código que dio.
  if (respuesta.status !== 303 || destino.pathname !== '/panel') {
    throw new ApiPhpError(
      respuesta.status,
      `el API no abrió la sesión de administración del demo (${respuesta.status} ${destino.pathname}${destino.search})`
    )
  }

  const galleta = respuesta.headers
    .getSetCookie()
    .find((linea) => linea.startsWith('oci_sesion='))
  if (!galleta) {
    throw new ApiPhpError(0, 'el API abrió sesión pero no emitió su cookie')
  }

  sesion = galleta.split(';')[0] as string
  return sesion
}

/** Se llama cuando el API dice que la sesión no vale, para no reutilizar una cookie muerta. */
export function olvidarSesionAdmin(): void {
  sesion = null
}
