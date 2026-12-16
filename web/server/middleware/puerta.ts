/**
 * La puerta de las superficies que tienen dueño: el panel administrativo y el portal del
 * empleado.
 *
 * El demo tiene tres sistemas con reglas de acceso distintas, y éstas dos no son públicas:
 *
 *  · `/admin`, `/admin/turnos`, `/admin/informe` piden **sesión con rol que lea el portal**
 *    (supervisor o administrador). El portal de un centro dice quién está fichado y a qué
 *    hora: enseñarlo sin sesión no es un demo, es una fuga.
 *  · `/mis-marcas` pide **sesión de esa persona**, porque es su historial.
 *
 * La decisión **no se toma aquí**: se le pregunta al API con la cookie de quien está mirando.
 * Si no hay sesión contesta `401`; si el rol no alcanza, `403`. Esta capa sólo traduce esa
 * respuesta a una puerta de página (un `303` al formulario de entrada con el destino de
 * vuelta, o un `403` que dice lo que pasa). Si el API no contesta, no se inventa una sesión:
 * la pantalla enseña el problema.
 *
 * Cortar aquí y no en cada página es lo que hace que la puerta valga: sin este middleware,
 * ocultar un enlace en la interfaz no protege nada.
 */
import { createError, getRequestURL, sendRedirect, type H3Event } from 'h3'
import type { ResultadoEstado } from '../utils/contrato'
import { leerEstado } from '../utils/estado'
import { leerPortal } from '../utils/portal'

/** El panel y sus pantallas. */
const ADMIN = /^\/admin(?:\/|$)/

/** El portal del empleado. */
const MIS_MARCAS = /^\/mis-marcas$/

/** El `303` al formulario de entrada, que vuelve a la pantalla pedida después de entrar. */
function aEntrar(event: H3Event, ruta: string): Promise<void> | void {
  return sendRedirect(event, `/entrar?destino=${encodeURI(ruta)}`, 303)
}

export default defineEventHandler(async (event: H3Event) => {
  if (event.method !== 'GET' && event.method !== 'HEAD') return

  const url = getRequestURL(event)
  const ruta = url.pathname

  if (MIS_MARCAS.test(ruta)) {
    // `estado-php` ya pidió el estado con la cookie de quien mira; si por orden de middleware
    // no estuviera, se pide aquí. Un problema del API no es «sin sesión»: pasa a la pantalla.
    const preparado = event.context.estadoPhp as ResultadoEstado | undefined
    const resultado = preparado ?? (await leerEstado(event))

    if ('estado' in resultado && resultado.estado.trabajador === null) {
      return aEntrar(event, '/mis-marcas')
    }

    return
  }

  if (ADMIN.test(ruta)) {
    const resultado = await leerPortal(event)
    if ('error' in resultado) {
      if (resultado.error.codigo === 401) {
        return aEntrar(event, ruta)
      }
      if (resultado.error.codigo === 403) {
        // Hay sesión, pero no es de quien lee el portal: se dice, no se finge una entrada.
        throw createError({
          statusCode: 403,
          statusMessage: 'Sin permiso para el panel',
          message: 'El panel administrativo lo abre una cuenta con rol de supervisor o administración.'
        })
      }
    }
  }
})
