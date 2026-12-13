import { construirEstado } from '../utils/estado'
import { sinCache } from '../utils/sesion'

/** Estado que pinta la pantalla. Una sola forma para web y terminal. */
export default defineEventHandler((event) => {
  sinCache(event)
  const q = getQuery(event)
  const marca = typeof q.marca === 'string' ? q.marca : undefined
  return construirEstado(event, { marca, duplicada: q.duplicada === '1' })
})
