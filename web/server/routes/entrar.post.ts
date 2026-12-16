/**
 * POST del formulario de entrada. El API verifica la contraseña, cuenta los intentos y
 * emite la cookie: aquí sólo se reenvía el cuerpo y se sigue su redirección.
 *
 * El único añadido de esta capa es el **destino**: la puerta manda a `/entrar?destino=/admin`
 * cuando alguien pide una superficie con dueño sin sesión, y después de entrar se vuelve a
 * ella en vez de caer en el fichaje. El destino se valida contra una lista corta —viaja en la
 * URL, así que es entrada de cualquiera— y el API no lo ve: no decide sesiones.
 */
import { destinoPermitido } from '../utils/destino'
import { formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../utils/api-php'
import { seguirAlApi } from '../utils/seguir'

export default defineEventHandler(async (event) => {
  const cuerpo = await formularioCrudo(event)
  const destino = destinoPermitido(new URLSearchParams(cuerpo).get('destino'))

  try {
    const respuesta = await pedirPhp(event, '/entrar', { metodo: 'POST', cuerpo, tipo: TIPO_FORMULARIO })
    return await seguirAlApi(event, respuesta, {
      volver: '/entrar',
      // `/panel` del API es el fichaje de esta interfaz; si se pidió otra pantalla, se vuelve
      // a ella. Un acceso fallido sigue yendo a `/entrar?error=…`, como siempre.
      traducir: (ruta) => (ruta === '/fichar' ? destino : ruta)
    })
  } catch {
    // Sin API no se entra: se dice en la pantalla, no se deja muda.
    return sendRedirect(event, '/entrar?error=api&api=0', 303)
  }
})
