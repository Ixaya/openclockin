/**
 * Qué hacer con la respuesta del API a un formulario.
 *
 * El API contesta con `303` y una `Location`; la interfaz no reinterpreta nada: sigue al
 * API. Cuando el API no contesta una redirección —un 404, un 403, un 500— la pantalla lo
 * dice con su código, en vez de fingir que la marca se guardó.
 */
import { sendRedirect, type H3Event } from 'h3'
import { esRedireccion, rutaEquivalente, type RespuestaPhp } from './api-php'

export interface Destino {
  /** Ruta de esta interfaz a la que se vuelve cuando el API falla. */
  volver: string
  /** Qué decir si el API no tiene esa ruta (404). */
  falta?: string
  /** Traducción de la `Location` del API a una ruta de esta interfaz. */
  traducir?: (ruta: string) => string
}

export async function seguirAlApi(event: H3Event, respuesta: RespuestaPhp, destino: Destino): Promise<void> {
  if (esRedireccion(respuesta.estado) && respuesta.ubicacion) {
    const ruta = rutaEquivalente(respuesta.ubicacion)
    await sendRedirect(event, destino.traducir ? destino.traducir(ruta) : ruta, 303)
    return
  }

  if (respuesta.estado === 404 && destino.falta) {
    await sendRedirect(event, `${destino.volver}?error=${destino.falta}`, 303)
    return
  }

  await sendRedirect(event, `${destino.volver}?error=api&api=${respuesta.estado}`, 303)
}
