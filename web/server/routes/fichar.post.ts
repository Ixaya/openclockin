/**
 * POST del formulario de fichaje (web), sin JavaScript de por medio.
 *
 * `_csrf`, `_idem` y `tipo` viajan al API tal cual: la idempotencia, la hora y el tipo de
 * marca son suyos. La confirmación se sigue por la `Location` que él devuelve.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../utils/api-php'
import { seguirAlApi } from '../utils/seguir'

export default defineEventHandler(async (event) => {
  const cuerpo = await formularioCrudo(event)
  try {
    const respuesta = await pedirPhp(event, '/fichar', { metodo: 'POST', cuerpo, tipo: TIPO_FORMULARIO })
    return await seguirAlApi(event, respuesta, { volver: '/fichar' })
  } catch {
    return sendRedirect(event, '/fichar?error=api&api=0', 303)
  }
})
