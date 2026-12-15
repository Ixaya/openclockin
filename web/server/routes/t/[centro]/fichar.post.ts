/**
 * El mismo POST de fichaje, desde el terminal fijo: el API deja la marca con origen
 * «terminal» y la atribuye a quien el terminal tenga identificado.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../utils/api-php'
import { seguirAlApi } from '../../../utils/seguir'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`
  const cuerpo = await formularioCrudo(event)

  try {
    const respuesta = await pedirPhp(event, `/t/${encodeURIComponent(centro)}/fichar`, {
      metodo: 'POST',
      cuerpo,
      tipo: TIPO_FORMULARIO
    })
    // La confirmación del API apunta a /fichar?marca=…; en el terminal, a su pantalla.
    return await seguirAlApi(event, respuesta, {
      volver,
      falta: 'terminal',
      traducir: (ruta) => `${volver}${ruta.includes('?') ? ruta.slice(ruta.indexOf('?')) : ''}`
    })
  } catch {
    return sendRedirect(event, `${volver}?error=api&api=0`, 303)
  }
})
