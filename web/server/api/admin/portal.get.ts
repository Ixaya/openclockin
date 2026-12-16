/**
 * El portal administrativo, tal como lo contesta el API.
 *
 * No se recalcula nada: se devuelve su respuesta con su forma, y si el API falla se devuelve
 * el problema con el código que dio (nunca una lista vacía disfrazada de «no hay nadie»).
 */
import { getQuery, setResponseHeader, setResponseStatus, type H3Event } from 'h3'
import { leerPortal } from '../../utils/portal'

export default defineEventHandler(async (event: H3Event) => {
  const q = getQuery(event)

  const resultado = await leerPortal(event, {
    dia: typeof q.dia === 'string' ? q.dia : undefined,
    centro: typeof q.centro === 'string' ? q.centro : undefined
  })

  setResponseHeader(event, 'cache-control', 'no-store')

  if ('error' in resultado) {
    setResponseStatus(event, resultado.error.codigo >= 400 ? resultado.error.codigo : 502)
    return { error: resultado.error }
  }

  return { portal: resultado.portal }
})
