/**
 * La forma que el API de fichaje contesta, copiada de `web/docs/API-CONTRACT.md`.
 *
 * Este fichero es **sólo tipos y la comprobación mínima de forma**: no calcula nada, no
 * rellena huecos y no tiene valores por defecto. Si el API contesta otra cosa, se dice; no
 * se completa a mano.
 */

export const TIPOS = [
  'entrada',
  'salida',
  'comida_inicio',
  'comida_fin',
  'pausa_inicio',
  'pausa_fin'
] as const

export type TipoMarca = (typeof TIPOS)[number]
export type Origen = 'web' | 'terminal' | 'api'
export type EstadoSello = 'sellada' | 'en_cola'

export interface Sello {
  estado: EstadoSello
  /** serialNumber del TSTInfo. Nulo mientras está en cola. */
  folio: string | null
  /** OID de política del PSC. */
  politica: string | null
  /** genTime: desde cuándo existe el mensaje (A.5.2). */
  selloUtc: string | null
  intentos: number
}

export interface Marca {
  id: string
  tipo: TipoMarca
  etiqueta: string
  /** Instante del servidor, ISO 8601 en UTC. */
  servidorUtc: string
  origen: Origen
  /** Capturada sin red en un terminal o en un fichero y incorporada después. */
  alternativa?: boolean
  /** Desvío declarado del reloj del terminal, en segundos (sólo marca alterna). */
  desvioRelojSegundos?: number | null
  /** Cuándo entró al libro (sólo marca alterna). */
  incorporadoEn?: string | null
  /** SHA-256 del documento canónico v1, tal como lo calculó el libro. */
  hash: string
  sello: Sello
}

export interface Correccion extends Marca {
  autor: string | null
  motivo: string | null
  corrigeA: string | null
}

export interface Accion {
  tipo: TipoMarca
  /** Texto del botón: lo que dice antes de pulsarlo. */
  etiqueta: string
  /** Qué se va a hacer: «Vas a fichar <que>». */
  que: string
  detalle: string
  principal: boolean
}

export interface EstadoTurno {
  inicioUtc: string
  trabajadoSeg: number
  enComida: boolean
  enPausa: boolean
}

export interface EstadoApi {
  servidor: { ahoraUtc: string; zona: string; dia: string }
  modo: Origen
  /**
   * La cuenta de la sesión, o `null` si no hay sesión. Una cuenta con `rol` y sin
   * `trabajador` es una cuenta que no ficha (administración), no una sesión caída.
   */
  cuenta?: { codigo: string; rol: string } | null
  trabajador: { id: string; nombre: string } | null
  centro: { id: string; nombre: string; token: string } | null
  turno: EstadoTurno | null
  ultima: Marca | null
  acciones: { principal: Accion | null; secundarias: Accion[] }
  formulario: { csrf: string; idem: string; destino: string } | null
  confirmacion: { marca: Marca; duplicada: boolean } | null
  sellado: { activo: boolean; enCola: number }
  periodo: Correccion[]
}

/** Lo que el API no pudo dar. `codigo` es su HTTP (`0` si no hubo respuesta). */
export interface ProblemaApi {
  codigo: number
  mensaje: string
}

export type ResultadoEstado = { estado: EstadoApi } | { error: ProblemaApi }

/** Las once claves del contrato: si falta una, la respuesta no sirve para pintar nada. */
const CLAVES = [
  'acciones',
  'centro',
  'confirmacion',
  'formulario',
  'modo',
  'periodo',
  'sellado',
  'servidor',
  'trabajador',
  'turno',
  'ultima'
] as const

/** ¿Trae la forma del contrato? Devuelve el motivo cuando no, sin arreglarla. */
export function motivoDeForma(valor: unknown): string | null {
  if (typeof valor !== 'object' || valor === null || Array.isArray(valor)) {
    return 'el API no devolvió un objeto de estado'
  }
  const faltan = CLAVES.filter((clave) => !(clave in (valor as Record<string, unknown>)))
  if (faltan.length > 0) {
    return `al estado del API le faltan claves del contrato: ${faltan.join(', ')}`
  }
  const servidor = (valor as EstadoApi).servidor
  if (!servidor || typeof servidor.ahoraUtc !== 'string' || typeof servidor.zona !== 'string') {
    return 'el estado del API no trae la hora y la zona del servidor'
  }
  return null
}
