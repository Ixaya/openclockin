/**
 * POST de salida. La sesión la borra el API —es suya— y aquí sólo se sigue su redirección.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../utils/api-php'
import { seguirAlApi } from '../utils/seguir'

export default defineEventHandler(async (event) => {
  const cuerpo = await formularioCrudo(event)
  try {
    const respuesta = await pedirPhp(event, '/salir', { metodo: 'POST', cuerpo, tipo: TIPO_FORMULARIO })
    return await seguirAlApi(event, respuesta, { volver: '/fichar' })
  } catch {
    return sendRedirect(event, '/fichar?error=api&api=0', 303)
  }
})
