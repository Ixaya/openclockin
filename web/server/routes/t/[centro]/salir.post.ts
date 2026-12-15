/**
 * «No soy yo»: el terminal vuelve al teclado.
 *
 * La identificación del terminal la emite el API, así que es él quien la cierra; hasta que
 * esa ruta exista no hay nada que borrar aquí (y esta capa no guarda sesiones: si lo
 * hiciera, el producto tendría dos dueños de la identidad).
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../utils/api-php'
import { esRedireccion } from '../../../utils/api-php'
import { seguirAlApi } from '../../../utils/seguir'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`
  const cuerpo = await formularioCrudo(event)

  try {
    const respuesta = await pedirPhp(event, `${volver}/salir`, {
      metodo: 'POST',
      cuerpo,
      tipo: TIPO_FORMULARIO
    })
    if (esRedireccion(respuesta.estado)) {
      return await seguirAlApi(event, respuesta, { volver })
    }
  } catch {
    /* sin API no hay nada que cerrar: se vuelve al teclado */
  }

  return sendRedirect(event, volver, 303)
})
