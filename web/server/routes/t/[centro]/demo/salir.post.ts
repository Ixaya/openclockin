/**
 * «Siguiente persona» del demo: cierra la sesión del API y olvida la marca de pantalla.
 *
 * Cerrar la sesión es del API (`POST /salir`); aquí sólo se reenvía el formulario y se borra
 * `oci_demo_terminal`, que es lo que devuelve el terminal a la lista corta. Si el API no
 * contesta, la marca se borra igual: la pantalla nunca se queda pegada a una persona.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../../utils/api-php'
import { olvidarDemo } from '../../../../utils/demo'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`
  const cuerpo = await formularioCrudo(event)

  try {
    await pedirPhp(event, '/salir', { metodo: 'POST', cuerpo, tipo: TIPO_FORMULARIO })
  } catch {
    /* sin API no hay sesión que cerrar; la pantalla vuelve a la lista igual */
  }

  olvidarDemo(event)
  return sendRedirect(event, volver, 303)
})
