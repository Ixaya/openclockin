/**
 * El contrato del portal administrativo y del informe, tal como lo sirve el API PHP.
 *
 * Igual que `contrato.ts`, este fichero es **tipos y comprobación mínima de forma**: no
 * calcula horas, no rellena días y no inventa un estado. Lo que el API no mande, no se pinta.
 *
 * La sesión que viaja en cada petición es **la de quien está mirando**, no una cuenta de
 * servicio: esta capa reenvía la cookie del navegador y el API decide con ella (401 sin
 * sesión, 403 si el rol no puede leer el portal). Aquí no hay ninguna identidad propia, y
 * por eso el panel no se puede abrir sin entrar.
 *
 * La forma está declarada en `docs/HTTP-API.md` (rutas `/api/admin/portal` y `/api/informe`).
 */
import type { H3Event } from 'h3'
import { ApiPhpError, pedirPhp } from './api-php'
import type { EstadoSello, ProblemaApi } from './contrato'

/** Una marca del día, con el estado de su sello tal como está en la base. */
export interface MarcaPortal {
  id: string
  tipo: string
  etiqueta: string
  /** Hora local del centro (`HH:MM`): la calcula PostgreSQL, no esta capa. */
  horaLocal: string
  /** Instante exacto del servidor, ISO 8601 en UTC. */
  servidorUtc: string
  centro: string
  origen: string
  sello: {
    estado: EstadoSello
    folio: string | null
    politica: string | null
    selloUtc: string | null
    intentos: number
  }
  corrigeA: string | null
}

export interface UltimaMarca {
  tipo: string
  etiqueta: string
  /** Día de trabajo de esa marca (`AAAA-MM-DD`). */
  dia: string
  horaLocal: string
  servidorUtc: string
  sello: MarcaPortal['sello']
}

export interface TrabajadorPortal {
  codigo: string
  nombre: string
  activo: boolean
  estado: 'en_turno' | 'sin_turno'
  entrada: string | null
  salida: string | null
  enCurso: boolean
  ultima: UltimaMarca | null
  marcas: MarcaPortal[]
}

export interface PortalApi {
  servidor: { ahoraUtc: string; zona: string; dia: string }
  dia: string
  centro: { id: string; nombre: string; token: string } | null
  sellado: { activo: boolean }
  trabajadores: TrabajadorPortal[]
  totales: { trabajadores: number; enTurno: number; sinTurno: number; marcas: number }
}

export interface Incidencia {
  tipo: string
  detalle: string
}

export interface DiaInforme {
  dia: string
  centros: string
  entrada: string | null
  salida: string | null
  comida_minutos: number
  pausa_minutos: number
  segundos: number
  hhmm: string
  horas: string
  incidencias: Incidencia[]
}

export interface TrabajadorInforme {
  codigo: string
  nombre: string
  centros: string
  dias_con_marca: number
  dias_sin_marca: number
  segundos: number
  hhmm: string
  horas: string
  incidencias: number
  dias: DiaInforme[]
}

export interface InformeApi {
  periodo: { desde: string; hasta: string; preset: string; zona: string }
  trabajadores: TrabajadorInforme[]
  totales: { trabajadores: number; dias: number; incidencias: number; segundos: number }
  /** Las etiquetas de las incidencias, publicadas por la pieza del informe. */
  incidencias_etiqueta: Record<string, string>
}

export type ResultadoPortal = { portal: PortalApi } | { error: ProblemaApi }
export type ResultadoInforme = { informe: InformeApi } | { error: ProblemaApi }

export interface ConsultaPortal {
  /** Día de trabajo; vacío = el de hoy del centro, lo decide el API. */
  dia?: string
  centro?: string
}

export interface ConsultaInforme {
  desde?: string
  hasta?: string
  periodo?: string
  centro?: string
  trabajador?: string
}

function cola(parametros: Record<string, string | undefined>): string {
  const busqueda = new URLSearchParams()
  for (const [clave, valor] of Object.entries(parametros)) {
    if (valor !== undefined && valor !== '') busqueda.set(clave, valor)
  }
  return busqueda.size > 0 ? `?${busqueda.toString()}` : ''
}

/**
 * Una petición JSON con la sesión de quien está mirando. Si el API no contesta lo que dice el
 * contrato, se devuelve el problema con su código: nunca un panel vacío que se lea como «no
 * hay nadie fichado». Un `401`/`403` del API viaja tal cual hasta quien pidió la pantalla.
 */
async function pedirJson(event: H3Event, ruta: string): Promise<{ cuerpo: unknown } | { error: ProblemaApi }> {
  let respuesta
  try {
    respuesta = await pedirPhp(event, ruta)
  } catch (causa) {
    const fallo = causa as ApiPhpError
    return { error: { codigo: fallo.estado, mensaje: fallo.message } }
  }

  let cuerpo: unknown
  try {
    cuerpo = JSON.parse(respuesta.cuerpo)
  } catch {
    return { error: { codigo: respuesta.estado, mensaje: `el API no devolvió JSON en ${ruta}` } }
  }

  if (respuesta.estado !== 200) {
    const detalle = (cuerpo as { detalle?: unknown }).detalle
    return {
      error: {
        codigo: respuesta.estado,
        mensaje: typeof detalle === 'string' ? detalle : `el API contestó ${respuesta.estado} en ${ruta}`
      }
    }
  }

  return { cuerpo }
}

/** `GET /api/admin/portal`: trabajadores, estado del día y marcas con su sello. */
export async function leerPortal(event: H3Event, consulta: ConsultaPortal = {}): Promise<ResultadoPortal> {
  const resultado = await pedirJson(event, `/api/admin/portal${cola({ dia: consulta.dia, centro: consulta.centro })}`)
  if ('error' in resultado) return resultado

  const portal = resultado.cuerpo as Partial<PortalApi>
  if (!Array.isArray(portal.trabajadores) || typeof portal.dia !== 'string' || !portal.servidor) {
    return { error: { codigo: 200, mensaje: 'el portal del API no trae el día ni la lista de trabajadores' } }
  }

  return { portal: portal as PortalApi }
}

/** `GET /api/informe`: horas e incidencias por trabajador y periodo. */
export async function leerInforme(event: H3Event, consulta: ConsultaInforme = {}): Promise<ResultadoInforme> {
  const resultado = await pedirJson(event, `/api/informe${cola({ ...consulta })}`)
  if ('error' in resultado) return resultado

  const informe = resultado.cuerpo as Partial<InformeApi>
  if (!informe.periodo || !Array.isArray(informe.trabajadores)) {
    return { error: { codigo: 200, mensaje: 'el informe del API no trae el periodo ni los trabajadores' } }
  }

  return {
    informe: {
      ...(informe as InformeApi),
      incidencias_etiqueta: informe.incidencias_etiqueta ?? {}
    }
  }
}
