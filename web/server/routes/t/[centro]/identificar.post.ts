/**
 * Identificación en el terminal fijo: PIN o tarjeta del centro.
 *
 * El PIN y la cookie del terminal los tiene que validar y emitir el API, como el resto de
 * la sesión. Esta ruta le reenvía el formulario tal cual. Si el API todavía no sirve esa
 * ruta, la pantalla lo dice con esas palabras en vez de identificar a nadie por su cuenta:
 * esta capa no conoce ningún PIN ni los trabajadores de un centro.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../utils/api-php'
import { seguirAlApi } from '../../../utils/seguir'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`
  const cuerpo = await formularioCrudo(event)

  try {
    const respuesta = await pedirPhp(event, `${volver}/identificar`, {
      metodo: 'POST',
      cuerpo,
      tipo: TIPO_FORMULARIO
    })
    return await seguirAlApi(event, respuesta, { volver, falta: 'terminal' })
  } catch {
    return sendRedirect(event, `${volver}?error=api&api=0`, 303)
  }
})
