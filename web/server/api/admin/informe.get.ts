/**
 * El informe del periodo, tal como lo contesta el API: las horas, los días y las incidencias
 * los calcula él. Esta ruta no suma ni redondea nada.
 */
import { getQuery, setResponseHeader, setResponseStatus, type H3Event } from 'h3'
import { leerInforme } from '../../utils/portal'

export default defineEventHandler(async (event: H3Event) => {
  const q = getQuery(event)
  const texto = (valor: unknown): string | undefined =>
    typeof valor === 'string' && valor !== '' ? valor : undefined

  const resultado = await leerInforme(event, {
    desde: texto(q.desde),
    hasta: texto(q.hasta),
    periodo: texto(q.periodo),
    centro: texto(q.centro),
    trabajador: texto(q.trabajador)
  })

  setResponseHeader(event, 'cache-control', 'no-store')

  if ('error' in resultado) {
    setResponseStatus(event, resultado.error.codigo >= 400 ? resultado.error.codigo : 502)
    return { error: resultado.error }
  }

  return { informe: resultado.informe }
})
