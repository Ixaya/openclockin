/**
 * Cliente del API de fichaje (PHP).
 *
 * Regla de la casa, y no es un detalle de estilo: **PHP es el dueño del estado y de la
 * sesión**. Esta capa no guarda nada, no decide la hora y no habla con PostgreSQL; pide,
 * reenvía la cookie y devuelve lo que el API contestó —incluidos sus errores, que se
 * muestran tal cual.
 *
 * El único estado que vive aquí es el de la petición HTTP en curso (`H3Event`), y dura lo
 * que dura la respuesta.
 */
import { appendResponseHeader, getHeader, setResponseHeader, type H3Event } from 'h3'

/** Error del API o de la red: nunca se disimula, se devuelve al que pidió. */
export class ApiPhpError extends Error {
  /** Código HTTP del API; `0` si ni siquiera hubo respuesta. */
  readonly estado: number

  constructor(estado: number, mensaje: string) {
    super(mensaje)
    this.name = 'ApiPhpError'
    this.estado = estado
  }
}

/** Dirección del API. Sin ella no hay producto: fallar aquí es mejor que inventar datos. */
function base(): string {
  const configurada = (process.env.OPENCLOCKIN_API_PHP ?? '').trim()
  if (configurada === '') {
    throw new ApiPhpError(0, 'la interfaz no tiene configurada la dirección del API (OPENCLOCKIN_API_PHP)')
  }
  return configurada.replace(/\/+$/, '')
}

/**
 * La misma dirección, para los módulos que hablan con el API **sin un navegador detrás**: el
 * portal administrativo entra con la cuenta de demostración del servidor, no con la sesión de
 * quien mira. Se expone aquí y no se copia para que la dirección del API siga viviendo en un
 * solo sitio.
 */
export function basePhp(): string {
  return base()
}

export interface RespuestaPhp {
  estado: number
  /** `Location` sin interpretar, tal cual la mandó el API. */
  ubicacion: string | null
  cuerpo: string
  tipo: string
}

const ESPERA_MS = 5_000

export interface OpcionesPhp {
  metodo?: 'GET' | 'POST'
  cuerpo?: string
  tipo?: string
}

/**
 * Una petición al API. Reenvía la cookie del navegador y devuelve al navegador la que el
 * API emita: la sesión es suya, también el momento en que se estrena.
 */
export async function pedirPhp(event: H3Event, ruta: string, opciones: OpcionesPhp = {}): Promise<RespuestaPhp> {
  const cabeceras: Record<string, string> = { accept: 'application/json, text/html' }

  const cookie = getHeader(event, 'cookie')
  if (cookie) cabeceras.cookie = cookie
  if (opciones.tipo) cabeceras['content-type'] = opciones.tipo

  let respuesta: Response
  try {
    respuesta = await fetch(`${base()}${ruta}`, {
      method: opciones.metodo ?? 'GET',
      headers: cabeceras,
      body: opciones.cuerpo,
      redirect: 'manual',
      signal: AbortSignal.timeout(ESPERA_MS)
    })
  } catch (causa) {
    throw new ApiPhpError(0, `no se pudo hablar con el API: ${(causa as Error).message}`)
  }

  // La cookie que emite el API es la sesión del navegador: se reenvía tal cual.
  for (const galleta of respuesta.headers.getSetCookie()) {
    appendResponseHeader(event, 'set-cookie', galleta)
  }

  // La hora que se pinta es la del API —la de PostgreSQL—, no la de este proceso.
  const hora = respuesta.headers.get('x-hora-del-servidor')
  if (hora) setResponseHeader(event, 'x-hora-del-servidor', hora)
  setResponseHeader(event, 'cache-control', 'no-store')

  return {
    estado: respuesta.status,
    ubicacion: respuesta.headers.get('location'),
    cuerpo: await respuesta.text(),
    tipo: respuesta.headers.get('content-type') ?? ''
  }
}

/**
 * Una petición al API que devuelve los **bytes** de la respuesta, sin decodificar.
 *
 * Es lo que necesita la descarga del CSV: `Response.text()` se come el BOM y una hoja de
 * cálculo en español deja de reconocer el UTF-8. La sesión que viaja es la del navegador,
 * igual que en `pedirPhp`: aquí no hay ninguna identidad de servicio.
 */
export async function pedirPhpCrudo(event: H3Event, ruta: string): Promise<RespuestaCruda> {
  const cabeceras: Record<string, string> = { accept: 'text/csv' }

  const cookie = getHeader(event, 'cookie')
  if (cookie) cabeceras.cookie = cookie

  let respuesta: Response
  try {
    respuesta = await fetch(`${base()}${ruta}`, {
      headers: cabeceras,
      redirect: 'manual',
      signal: AbortSignal.timeout(ESPERA_MS)
    })
  } catch (causa) {
    throw new ApiPhpError(0, `no se pudo hablar con el API: ${(causa as Error).message}`)
  }

  setResponseHeader(event, 'cache-control', 'no-store')

  return {
    estado: respuesta.status,
    bytes: new Uint8Array(await respuesta.arrayBuffer()),
    tipo: respuesta.headers.get('content-type') ?? '',
    disposicion: respuesta.headers.get('content-disposition')
  }
}

export interface RespuestaCruda {
  estado: number
  /** Los bytes tal cual, con el BOM incluido si el API lo puso. */
  bytes: Uint8Array
  tipo: string
  disposicion: string | null
}

/** ¿Es una redirección de las que el navegador tiene que seguir? */
export function esRedireccion(estado: number): boolean {
  return estado >= 300 && estado < 400
}

/**
 * Traduce la `Location` del API a una ruta de esta interfaz.
 *
 * El API y la interfaz usan los mismos nombres (`/fichar`, `/entrar`) porque el contrato es
 * uno solo; lo único que no coincide es `/panel`, que en PHP es la portada y aquí es el
 * fichaje.
 */
export function rutaEquivalente(ubicacion: string): string {
  const url = new URL(ubicacion, 'http://api.invalid')
  const destino = url.pathname === '/panel' ? '/fichar' : url.pathname
  return `${destino}${url.search}`
}

/** El cuerpo del formulario, tal cual llegó: el API decide qué hace con él. */
export async function formularioCrudo(event: H3Event): Promise<string> {
  const cuerpo = await readRawBody(event, 'utf8').catch(() => undefined)
  return typeof cuerpo === 'string' ? cuerpo : ''
}

export const TIPO_FORMULARIO = 'application/x-www-form-urlencoded'
