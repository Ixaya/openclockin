/**
 * `GET /salud` de la interfaz.
 *
 * El healthcheck del contenedor `web` (`deploy/compose.yaml`) y la verificación pública del
 * demo piden `/salud`, que construye el servidor PHP (base + migraciones + semilla). La
 * interfaz no sabe nada de la base: pregunta y repite la respuesta, así que un 200 aquí
 * prueba la cadena entera (web → api → db) y no sólo que Nitro esté vivo. Si la API no
 * contesta, 503 con `motivo: 'api'`, el único motivo que esta capa puede añadir a los tres
 * de `Salud` (`base` · `migraciones` · `semilla`).
 *
 * La dirección sale de `OPENCLOCKIN_API_PHP`, por `basePhp()`: la misma que usa el resto de
 * la interfaz, para que no haya dos nombres para lo mismo.
 *
 * Sin caché y sin sesión: es una sonda, no una página.
 */
import { setResponseHeader, setResponseStatus } from 'h3'
import { basePhp } from '../utils/api-php'

export default defineEventHandler(async (event) => {
  setResponseHeader(event, 'cache-control', 'no-store')

  try {
    const respuesta = await fetch(`${basePhp()}/salud`, {
      headers: { accept: 'application/json' },
      signal: AbortSignal.timeout(5_000)
    })
    setResponseStatus(event, respuesta.status)
    return await respuesta.json()
  } catch {
    // Red caída, API reiniciándose o respuesta que no es JSON: desde aquí es lo mismo.
    setResponseStatus(event, 503)
    return { ok: false, motivo: 'api' }
  }
})
