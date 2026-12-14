import { centroPorToken } from '../../../utils/dominio'
import { csrfValido, olvidarTerminal, sinCache } from '../../../utils/sesion'

/** «No soy yo»: el terminal vuelve al teclado sin dejar sesión abierta. */
export default defineEventHandler(async (event) => {
  sinCache(event)
  const token = String((event.context.params as Record<string, string>).centro ?? '')
  const centro = centroPorToken(token)
  if (!centro) throw createError({ statusCode: 404, statusMessage: 'Centro de trabajo desconocido' })

  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)
  if (!csrfValido(cuerpo)) return sendRedirect(event, `/t/${centro.token}?error=csrf`, 303)

  olvidarTerminal(event, centro)
  return sendRedirect(event, `/t/${centro.token}`, 303)
})
