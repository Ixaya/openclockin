import { cerrarSesion, csrfValido, sinCache } from '../utils/sesion'

export default defineEventHandler(async (event) => {
  sinCache(event)
  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)
  if (!csrfValido(cuerpo)) return sendRedirect(event, '/fichar?error=csrf', 303)
  cerrarSesion(event)
  return sendRedirect(event, '/entrar', 303)
})
