/** Datos para el selector de acceso de demostración (v1 sin gestión de usuarios). */
import { store } from '../utils/dominio'
import { sinCache, tokenCsrf } from '../utils/sesion'

export default defineEventHandler((event) => {
  sinCache(event)
  return {
    trabajadores: [...store().trabajadores.values()].map((t) => ({ id: t.id, nombre: t.nombre })),
    csrf: tokenCsrf()
  }
})
