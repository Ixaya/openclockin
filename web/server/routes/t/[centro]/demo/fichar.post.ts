/**
 * El fichaje de la entrada rápida del demo, sin JavaScript.
 *
 * Es el mismo `POST /fichar` del API —la hora, la idempotencia y el sello son suyos— con dos
 * cosas puestas por esta capa: el `centro` del enlace del terminal (para que la marca caiga
 * donde se está fichando) y la traducción de la `Location`, que el API apunta a `/fichar` y
 * aquí vuelve a la pantalla del centro con la marca.
 *
 * Sólo acepta el envío si el navegador trae la marca de pantalla del demo: por esta puerta no
 * se ficha sin pasar por la lista. El día que exista el terminal de producto
 * (`POST /t/<centro>/fichar`, t_b73fab0d) esto se borra y la pantalla usa su ruta.
 */
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../../utils/api-php'
import { codigoDemoEnPantalla } from '../../../../utils/demo'
import { seguirAlApi } from '../../../../utils/seguir'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`

  if (codigoDemoEnPantalla(event) === null) {
    return sendRedirect(event, `${volver}?error=demo-lista`, 303)
  }

  const campos = new URLSearchParams(await formularioCrudo(event))
  campos.set('centro', centro)

  try {
    const respuesta = await pedirPhp(event, '/fichar', {
      metodo: 'POST',
      cuerpo: campos.toString(),
      tipo: TIPO_FORMULARIO
    })
    // La confirmación del API apunta a /fichar?marca=…; en el terminal, a su pantalla.
    return await seguirAlApi(event, respuesta, {
      volver,
      traducir: (ruta) => `${volver}${ruta.includes('?') ? ruta.slice(ruta.indexOf('?')) : ''}`
    })
  } catch {
    return sendRedirect(event, `${volver}?error=api&api=0`, 303)
  }
})
