/**
 * Identificación en el terminal fijo: PIN o tarjeta del centro de trabajo.
 * No hay sesión permanente: la cookie dura 2 minutos y caduca sola.
 */
import {
  anotarIntento,
  csrfValido,
  identificarTerminal,
  pinBloqueado,
  pinCorrecto,
  sinCache,
  trabajadoresDelCentro
} from '../../../utils/sesion'
import { centroPorToken } from '../../../utils/dominio'

export default defineEventHandler(async (event) => {
  sinCache(event)
  const token = String((event.context.params as Record<string, string>).centro ?? '')
  const centro = centroPorToken(token)
  if (!centro) throw createError({ statusCode: 404, statusMessage: 'Centro de trabajo desconocido' })

  const volver = `/t/${centro.token}`
  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)

  if (!csrfValido(cuerpo)) return sendRedirect(event, `${volver}?error=csrf`, 303)

  const bloqueo = pinBloqueado(event, centro.id)
  if (bloqueo > 0) return sendRedirect(event, `${volver}?error=bloqueado&min=${bloqueo}`, 303)

  const pin = typeof cuerpo.pin === 'string' ? cuerpo.pin.trim() : ''
  const tarjeta = typeof cuerpo.tarjeta === 'string' ? cuerpo.tarjeta.trim() : ''
  if (!pin && !tarjeta) return sendRedirect(event, `${volver}?error=vacio`, 303)

  // Se recorren todos los del centro para no filtrar por tiempo qué PIN existe.
  const candidatos = trabajadoresDelCentro(centro.id)
  let identificado: typeof candidatos[number] | undefined
  for (const t of candidatos) {
    if (pin && pinCorrecto(t, pin)) identificado = t
    if (tarjeta && t.tarjetaId && t.tarjetaId === tarjeta) identificado = t
  }

  if (!identificado) {
    anotarIntento(event, centro.id, false)
    return sendRedirect(event, `${volver}?error=pin`, 303)
  }

  anotarIntento(event, centro.id, true)
  identificarTerminal(event, centro, identificado.id)
  return sendRedirect(event, volver, 303)
})
