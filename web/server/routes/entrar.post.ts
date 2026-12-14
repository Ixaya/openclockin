/**
 * Acceso de demostración. En producción la sesión la emite el backend PHP con la
 * gestión de usuarios real; aquí sólo se elige un trabajador para poder recorrer
 * la interfaz. Está rotulado como tal en la pantalla.
 */
import { trabajador } from '../utils/dominio'
import { csrfValido, iniciarSesion, sinCache } from '../utils/sesion'

export default defineEventHandler(async (event) => {
  sinCache(event)
  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)
  if (!csrfValido(cuerpo)) return sendRedirect(event, '/entrar?error=csrf', 303)

  const id = typeof cuerpo.trabajador === 'string' ? cuerpo.trabajador : ''
  const t = trabajador(id)
  if (!t) return sendRedirect(event, '/entrar?error=trabajador', 303)

  iniciarSesion(event, t.id)
  return sendRedirect(event, '/fichar', 303)
})
