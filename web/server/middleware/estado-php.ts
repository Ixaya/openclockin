/**
 * El estado del fichaje se pide una vez por pantalla, antes de pintarla.
 *
 * Vive en un middleware y no en cada página por una razón concreta: aquí es donde se puede
 * reenviar al navegador la cookie que emite el API. Una llamada interna desde la página no
 * devuelve cabeceras, y sin esa cookie el formulario que se pinta no valdría para el API —
 * el `_csrf` pertenece a una sesión que el navegador no tendría.
 */
import { getRequestURL, type H3Event } from 'h3'
import { leerEstado, type ConsultaEstado } from '../utils/estado'
import type { ResultadoEstado } from '../utils/contrato'

/** Las pantallas que se pintan con el estado del API. */
const PANTALLAS = [/^\/$/, /^\/fichar$/, /^\/mis-marcas$/, /^\/entrar$/, /^\/t\/[^/]+\/?$/]

export function esPantallaDelFichaje(ruta: string): boolean {
  return PANTALLAS.some((patron) => patron.test(ruta))
}

/** La consulta del contrato, tomada de la ruta: `/t/<centro>` es `?centro=<centro>`. */
export function consultaDeRuta(url: URL): ConsultaEstado {
  const terminal = /^\/t\/([^/]+)/.exec(url.pathname)
  return {
    centro: terminal ? decodeURIComponent(terminal[1] as string) : (url.searchParams.get('centro') ?? undefined),
    marca: url.searchParams.get('marca') ?? undefined,
    duplicada: url.searchParams.get('duplicada') === '1'
  }
}

export default defineEventHandler(async (event: H3Event) => {
  if (event.method !== 'GET' && event.method !== 'HEAD') return
  const url = getRequestURL(event)
  if (!esPantallaDelFichaje(url.pathname)) return

  try {
    event.context.estadoPhp = await leerEstado(event, consultaDeRuta(url))
  } catch (causa) {
    // Un fallo inesperado se enseña como problema del API, no se convierte en «sin marcas».
    event.context.estadoPhp = {
      error: { codigo: 0, mensaje: (causa as Error).message }
    } satisfies ResultadoEstado
  }
})
