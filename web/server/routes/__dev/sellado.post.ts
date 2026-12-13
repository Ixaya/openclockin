/**
 * Operación de prueba: simular el PSC caído. Es lo que permite demostrar (y
 * capturar) la confirmación «en cola de sellado». Sólo se expone si la instancia
 * arranca con OPENCLOCKIN_PERMITIR_OPS=1; en producción no existe.
 */
import { estadoSellado } from '../../utils/dominio'
import { sinCache } from '../../utils/sesion'

export default defineEventHandler(async (event) => {
  sinCache(event)
  if (process.env.OPENCLOCKIN_PERMITIR_OPS !== '1') {
    throw createError({ statusCode: 404, statusMessage: 'No disponible' })
  }
  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)
  const activo = String(cuerpo.activo ?? '') === '1'
  return { sellado: estadoSellado(activo) ? 'activo' : 'caido' }
})
