/**
 * Lectura del estado de fichaje: se lo pide al API y se lo devuelve a quien lo pidió.
 *
 * No hay cálculo aquí. La hora, el turno abierto, las acciones disponibles y el estado del
 * sello los decide PHP sobre el libro real; esto sólo arma la consulta, comprueba que la
 * respuesta tenga la forma del contrato y reenvía la cookie de la sesión.
 */
import type { H3Event } from 'h3'
import { ApiPhpError, pedirPhp } from './api-php'
import { motivoDeForma, type EstadoApi, type ResultadoEstado } from './contrato'

export interface ConsultaEstado {
  /** Centro del enlace del terminal (o del formulario). El API resuelve el código. */
  centro?: string
  /** Marca cuya confirmación se pide. */
  marca?: string
  duplicada?: boolean
}

/**
 * `GET /api/estado` del API, con `?marca=` y `?centro=` tal como los define el contrato.
 * Si el API no contesta o contesta otra cosa, se devuelve el problema —no un estado hueco,
 * que se pintaría como si el trabajador no tuviera marcas—.
 */
export async function leerEstado(event: H3Event, consulta: ConsultaEstado = {}): Promise<ResultadoEstado> {
  const parametros = new URLSearchParams()
  if (consulta.centro) parametros.set('centro', consulta.centro)
  if (consulta.marca) parametros.set('marca', consulta.marca)
  if (consulta.duplicada) parametros.set('duplicada', '1')
  const cola = parametros.size > 0 ? `?${parametros.toString()}` : ''

  let respuesta
  try {
    respuesta = await pedirPhp(event, `/api/estado${cola}`)
  } catch (error) {
    const fallo = error as ApiPhpError
    return { error: { codigo: fallo.estado, mensaje: fallo.message } }
  }

  if (respuesta.estado !== 200) {
    return {
      error: {
        codigo: respuesta.estado,
        mensaje: `el API contestó ${respuesta.estado} al pedir el estado del fichaje`
      }
    }
  }

  let cuerpo: unknown
  try {
    cuerpo = JSON.parse(respuesta.cuerpo)
  } catch {
    return { error: { codigo: respuesta.estado, mensaje: 'el API no devolvió JSON en el estado del fichaje' } }
  }

  const motivo = motivoDeForma(cuerpo)
  if (motivo !== null) {
    return { error: { codigo: respuesta.estado, mensaje: motivo } }
  }

  return { estado: cuerpo as EstadoApi }
}

/** Clave de caché del estado: la consulta forma parte de la clave o se pisa la confirmación. */
export function claveDeEstado(prefijo: string, consulta: ConsultaEstado = {}): string {
  return [prefijo, consulta.centro ?? '-', consulta.marca ?? '-', consulta.duplicada ? 'dup' : 'n'].join(':')
}
