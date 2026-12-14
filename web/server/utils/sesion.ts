/**
 * Sesión, CSRF y límite de intentos de PIN.
 *
 * Sin dependencias: cookies firmadas con HMAC y comparaciones en tiempo
 * constante. En producción la sesión del trabajador la emite el backend PHP;
 * `POST /entrar` es sólo el selector de demostración de la v1 (no hay gestión de
 * usuarios todavía) y está marcado como tal en la interfaz.
 */
import { createHash, createHmac, randomBytes, timingSafeEqual } from 'node:crypto'
import {
  deleteCookie,
  getCookie,
  getHeader,
  getQuery,
  setCookie,
  setHeader,
  type H3Event
} from 'h3'
import {
  centroPorToken,
  store,
  trabajador as buscarTrabajador,
  type Centro,
  type Origen,
  type Trabajador
} from './dominio'

const COOKIE_SESION = 'oci_sesion'
const COOKIE_TERMINAL_PREFIJO = 'oci_terminal_'
const VIDA_TERMINAL_MS = 120_000

const secreto: string = process.env.OPENCLOCKIN_SECRETO || randomBytes(32).toString('hex')

function firma(valor: string): string {
  return createHmac('sha256', secreto).update(valor, 'utf8').digest('base64url')
}

function igualesSeguro(a: string, b: string): boolean {
  const ba = Buffer.from(a, 'utf8')
  const bb = Buffer.from(b, 'utf8')
  if (ba.length !== bb.length) return false
  return timingSafeEqual(ba, bb)
}

function firmado(valor: string): string {
  return `${valor}.${firma(valor)}`
}

function leerFirmado(crudo: string | undefined): string | null {
  if (!crudo) return null
  const corte = crudo.lastIndexOf('.')
  if (corte <= 0) return null
  const valor = crudo.slice(0, corte)
  const esperado = crudo.slice(corte + 1)
  return igualesSeguro(esperado, firma(valor)) ? valor : null
}

/* ---------------------------------------------------------------- sesiones */

export interface Identidad {
  trabajador: Trabajador
  centro: Centro
  origen: Origen
}

const CONTEXT_KEY = '__openclockin_identidad'

/** Sesión web del trabajador. */
export function iniciarSesion(event: H3Event, trabajadorId: string): void {
  setCookie(event, COOKIE_SESION, firmado(trabajadorId), {
    httpOnly: true,
    sameSite: 'lax',
    path: '/',
    secure: false, // la instancia se sirve por HTTPS delante; ver README
    maxAge: 60 * 60 * 8
  })
}

export function cerrarSesion(event: H3Event): void {
  deleteCookie(event, COOKIE_SESION, { path: '/' })
}

/** Identificación del terminal fijo: caduca sola, no hay sesión permanente. */
export function identificarTerminal(
  event: H3Event,
  centro: Centro,
  trabajadorId: string
): void {
  const expira = Date.now() + VIDA_TERMINAL_MS
  setCookie(event, `${COOKIE_TERMINAL_PREFIJO}${centro.token}`, firmado(`${trabajadorId}|${expira}`), {
    httpOnly: true,
    sameSite: 'lax',
    path: `/t/${centro.token}`,
    secure: false,
    maxAge: Math.floor(VIDA_TERMINAL_MS / 1000)
  })
}

export function olvidarTerminal(event: H3Event, centro: Centro): void {
  deleteCookie(event, `${COOKIE_TERMINAL_PREFIJO}${centro.token}`, { path: `/t/${centro.token}` })
}

/** Quién está fichando, y desde dónde. Los dos contextos no se mezclan. */
export function identidad(event: H3Event): Identidad | null {
  const cache = event.context as Record<string, unknown>
  if (cache[CONTEXT_KEY]) return cache[CONTEXT_KEY] as Identidad

  const params = event.context.params as Record<string, string> | undefined
  const consulta = getQuery(event)
  const tokenTerminal =
    String(params?.centro ?? '') || (typeof consulta.centro === 'string' ? consulta.centro : '')
  const esTerminal = tokenTerminal !== ''

  let resultado: Identidad | null = null

  if (!esTerminal) {
    // Web: sólo la sesión del trabajador.
    const sesion = leerFirmado(getCookie(event, COOKIE_SESION))
    if (sesion) {
      const t = buscarTrabajador(sesion)
      const c = t ? centroPorToken(t.centroId) : undefined
      if (t && c) resultado = { trabajador: t, centro: c, origen: 'web' }
    }
  } else {
    // Terminal: sólo la identificación de ese centro, que caduca sola. Una
    // sesión web abierta en el mismo navegador NO identifica en el aparato.
    const centro = centroPorToken(tokenTerminal)
    if (centro) {
      const crudo = leerFirmado(getCookie(event, `${COOKIE_TERMINAL_PREFIJO}${centro.token}`))
      if (crudo) {
        const [trabajadorId, expira] = crudo.split('|')
        if (trabajadorId && expira && Number(expira) > Date.now()) {
          const t = buscarTrabajador(trabajadorId)
          if (t) resultado = { trabajador: t, centro, origen: 'terminal' }
        }
      }
    }
  }

  if (resultado) cache[CONTEXT_KEY] = resultado
  return resultado
}

/* ------------------------------------------------------------------- CSRF */

/**
 * Token de formulario sin estado: lleva su caducidad y una firma HMAC del
 * secreto del servidor. No depende de cookie, así que el HTML servido y la
 * petición interna que lo genera no se pueden desincronizar.
 */
const VIDA_CSRF_MS = 8 * 60 * 60 * 1000

export function tokenCsrf(): string {
  const expira = Date.now() + VIDA_CSRF_MS
  return `${expira}.${firma(`csrf:${expira}`)}`
}

export function csrfValido(cuerpo: Record<string, unknown>): boolean {
  const campo = typeof cuerpo._csrf === 'string' ? cuerpo._csrf : ''
  const corte = campo.indexOf('.')
  if (corte <= 0) return false
  const expira = Number(campo.slice(0, corte))
  const mac = campo.slice(corte + 1)
  if (!Number.isFinite(expira) || expira < Date.now() || !mac) return false
  return igualesSeguro(mac, firma(`csrf:${expira}`))
}

/* ------------------------------------------------------- PIN: intentos */

const intentos = new Map<string, { fallos: number; hasta: number }>()
const MAX_FALLOS = 5
const BLOQUEO_MS = 5 * 60_000

function ipDe(event: H3Event): string {
  const cabecera = getHeader(event, 'x-forwarded-for')
  if (cabecera) return cabecera.split(',')[0]!.trim()
  return event.node.req.socket.remoteAddress ?? 'desconocida'
}

export function pinBloqueado(event: H3Event, centroId: string): number {
  const registro = intentos.get(`${ipDe(event)}|${centroId}`)
  if (!registro) return 0
  if (registro.fallos < MAX_FALLOS) return 0
  const restan = registro.hasta - Date.now()
  return restan > 0 ? Math.ceil(restan / 60000) : 0
}

export function anotarIntento(event: H3Event, centroId: string, acertado: boolean): void {
  const clave = `${ipDe(event)}|${centroId}`
  if (acertado) {
    intentos.delete(clave)
    return
  }
  const actual = intentos.get(clave) ?? { fallos: 0, hasta: 0 }
  actual.fallos += 1
  actual.hasta = Date.now() + BLOQUEO_MS
  intentos.set(clave, actual)
}

export function trabajadoresDelCentro(centroId: string): Trabajador[] {
  return [...store().trabajadores.values()].filter((t) => t.centroId === centroId)
}

/** Compara el PIN contra el hash guardado, en tiempo constante. */
export function pinCorrecto(t: Trabajador, pin: string): boolean {
  const calculado = createHash('sha256').update(`openclockin:${pin}`, 'utf8').digest('hex')
  return igualesSeguro(calculado, t.pinHash)
}

/* -------------------------------------------------------------- cabeceras */

export function sinCache(event: H3Event): void {
  setHeader(event, 'cache-control', 'no-store, no-cache, must-revalidate')
  setHeader(event, 'pragma', 'no-cache')
  setHeader(event, 'x-hora-del-servidor', new Date().toISOString())
}
