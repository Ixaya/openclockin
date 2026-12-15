/**
 * El estado que pinta la pantalla, tal como lo contesta el API.
 *
 * No se recalcula nada aquí: se devuelve su respuesta con su forma, y si el API falla se
 * devuelve el problema con el código que dio (nunca un estado vacío disfrazado).
 */
import { getQuery, setResponseStatus, type H3Event } from 'h3'
import { leerEstado, type ConsultaEstado } from '../utils/estado'

export default defineEventHandler(async (event: H3Event) => {
  const q = getQuery(event)
  const consulta: ConsultaEstado = {
    centro: typeof q.centro === 'string' ? q.centro : undefined,
    marca: typeof q.marca === 'string' ? q.marca : undefined,
    duplicada: q.duplicada === '1'
  }

  const resultado = await leerEstado(event, consulta)
  setResponseHeader(event, 'cache-control', 'no-store')

  if ('error' in resultado) {
    const codigo = resultado.error.codigo >= 400 ? resultado.error.codigo : 502
    setResponseStatus(event, codigo)
    return { error: resultado.error }
  }

  return resultado.estado
})
