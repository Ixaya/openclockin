/**
 * POST del formulario de fichaje. Es el camino que funciona SIN JavaScript:
 * el navegador envía el formulario, el servidor registra y contesta con un 303 a
 * la confirmación servida. La mejora con JavaScript sólo añade el reloj en vivo
 * y el bloqueo del botón mientras se envía.
 */
import type { H3Event } from 'h3'
import { registrarMarca, TIPOS, type TipoMarca } from './dominio'
import { csrfValido, identidad, sinCache } from './sesion'

function destino(event: H3Event): string {
  const quien = identidad(event)
  if (quien?.origen === 'terminal') return `/t/${quien.centro.token}`
  return '/fichar'
}

export async function procesarFichaje(event: H3Event): Promise<void> {
  sinCache(event)
  const quien = identidad(event)
  const volver = destino(event)

  if (!quien) {
    const token = String((event.context.params as Record<string, string> | undefined)?.centro ?? '')
    return sendRedirect(event, token ? `/t/${token}?error=sesion` : '/entrar?motivo=sesion', 303)
  }

  const cuerpo = await readBody<Record<string, unknown>>(event).catch(() => ({}) as Record<string, unknown>)

  if (!csrfValido(cuerpo)) {
    return sendRedirect(event, `${volver}?error=csrf`, 303)
  }

  const tipo = String(cuerpo.tipo ?? '')
  if (!(TIPOS as readonly string[]).includes(tipo)) {
    return sendRedirect(event, `${volver}?error=tipo`, 303)
  }

  const idem = typeof cuerpo._idem === 'string' ? cuerpo._idem : undefined
  const { marca, duplicada } = registrarMarca({
    trabajadorId: quien.trabajador.id,
    centroId: quien.centro.id,
    tipo: tipo as TipoMarca,
    origen: quien.origen,
    idem
  })

  const url = `${volver}?marca=${encodeURIComponent(marca.id)}${duplicada ? '&duplicada=1' : ''}`
  return sendRedirect(event, url, 303)
}
