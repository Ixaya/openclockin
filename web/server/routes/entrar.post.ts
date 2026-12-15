/**
 * POST del formulario de entrada. El API verifica la contraseña, cuenta los intentos y
 * emite la cookie: aquí sólo se reenvía el cuerpo y se sigue su redirección.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../utils/api-php'
import { seguirAlApi } from '../utils/seguir'

export default defineEventHandler(async (event) => {
  const cuerpo = await formularioCrudo(event)
  try {
    const respuesta = await pedirPhp(event, '/entrar', { metodo: 'POST', cuerpo, tipo: TIPO_FORMULARIO })
    return await seguirAlApi(event, respuesta, { volver: '/entrar' })
  } catch {
    // Sin API no se entra: se dice en la pantalla, no se deja muda.
    return sendRedirect(event, '/entrar?error=api&api=0', 303)
  }
})
