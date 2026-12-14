/**
 * Construye el estado que pinta la pantalla de fichaje. Una sola forma para la
 * web, para el terminal y para la prueba de integración.
 */
import { getQuery, type H3Event } from 'h3'
import {
  centroPorToken,
  diaLocal,
  estadoSellado,
  ETIQUETA,
  marcaPorId,
  marcasDe,
  tramoAbierto,
  ultimaMarca,
  type Marca,
  type Origen,
  type TipoMarca
} from './dominio'
import { acciones, type Accion } from './acciones'
import { identidad, tokenCsrf } from './sesion'

export interface EstadoTurnoApi {
  inicioUtc: string
  trabajadoSeg: number
  enComida: boolean
  enPausa: boolean
}

export interface MarcaApi {
  id: string
  tipo: TipoMarca
  etiqueta: string
  servidorUtc: string
  origen: Origen
  hash: string
  sello: {
    estado: 'sellada' | 'en_cola'
    folio: string | null
    politica: string | null
    selloUtc: string | null
    intentos: number
  }
}

export interface CorreccionApi extends MarcaApi {
  autor: string | null
  motivo: string | null
  corrigeA: string | null
}

export interface EstadoApi {
  servidor: { ahoraUtc: string; zona: string; dia: string }
  modo: Origen
  trabajador: { id: string; nombre: string } | null
  centro: { id: string; nombre: string; token: string } | null
  turno: EstadoTurnoApi | null
  ultima: MarcaApi | null
  acciones: { principal: Accion | null; secundarias: Accion[] }
  formulario: { csrf: string; idem: string; destino: string } | null
  confirmacion: { marca: MarcaApi; duplicada: boolean } | null
  sellado: { activo: boolean; enCola: number }
  periodo: CorreccionApi[]
}

export function comoMarca(m: Marca): MarcaApi {
  return {
    id: m.id,
    tipo: m.tipo,
    etiqueta: ETIQUETA[m.tipo],
    servidorUtc: m.servidorUtc,
    origen: m.origen,
    hash: m.hash,
    sello: {
      estado: m.sello.estado,
      folio: m.sello.folio ?? null,
      politica: m.sello.politica ?? null,
      selloUtc: m.sello.selloUtc ?? null,
      intentos: m.sello.intentos
    }
  }
}

export function comoCorreccion(m: Marca): CorreccionApi {
  return {
    ...comoMarca(m),
    autor: m.autorCorreccion ?? null,
    motivo: m.motivoCorreccion ?? null,
    corrigeA: m.corrigeA ?? null
  }
}

function idemNuevo(): string {
  return crypto.randomUUID()
}

export function construirEstado(event: H3Event, opciones: { marca?: string; duplicada?: boolean } = {}): EstadoApi {
  const ahora = new Date()
  const zona = (useRuntimeConfig(event).zonaHoraria as string) || 'America/Mexico_City'
  const quien = identidad(event)
  const consulta = getQuery(event)
  const tokenConsulta =
    typeof consulta.centro === 'string'
      ? consulta.centro
      : String((event.context.params as Record<string, string> | undefined)?.centro ?? '')

  const base: EstadoApi = {
    servidor: { ahoraUtc: ahora.toISOString(), zona, dia: diaLocal(zona, ahora) },
    modo: quien?.origen ?? 'web',
    trabajador: quien ? { id: quien.trabajador.id, nombre: quien.trabajador.nombre } : null,
    centro: quien ? { id: quien.centro.id, nombre: quien.centro.nombre, token: quien.centro.token } : null,
    turno: null,
    ultima: null,
    acciones: { principal: null, secundarias: [] },
    formulario: null,
    confirmacion: null,
    sellado: { activo: estadoSellado(), enCola: 0 },
    periodo: []
  }

  // El formulario se emite siempre: también el teclado del terminal, que se
  // pinta antes de saber quién es, necesita su token CSRF.
  const tokenDestino = quien?.origen === 'terminal' ? quien.centro.token : tokenConsulta
  base.formulario = {
    csrf: tokenCsrf(),
    idem: idemNuevo(),
    destino: tokenDestino ? `/t/${tokenDestino}/fichar` : '/fichar'
  }

  if (!quien) {
    // En el terminal el centro se conoce por el enlace aunque nadie esté identificado.
    const soloCentro = tokenConsulta ? centroPorToken(tokenConsulta) : undefined
    if (soloCentro) {
      base.centro = { id: soloCentro.id, nombre: soloCentro.nombre, token: soloCentro.token }
    }
    return base
  }

  const tramo = tramoAbierto(quien.trabajador.id, ahora)
  const ultima = ultimaMarca(quien.trabajador.id)
  const { principal, secundarias } = acciones(tramo)

  base.turno = tramo
    ? {
        inicioUtc: tramo.inicioUtc,
        trabajadoSeg: tramo.trabajadoSeg,
        enComida: tramo.enComida,
        enPausa: tramo.enPausa
      }
    : null
  base.ultima = ultima ? comoMarca(ultima) : null
  base.acciones = { principal, secundarias }
  base.periodo = marcasDe(quien.trabajador.id)
    .slice(0, 40)
    .map(comoCorreccion)

  if (opciones.marca) {
    const m = marcaPorId(opciones.marca)
    if (m && m.trabajadorId === quien.trabajador.id) {
      base.confirmacion = { marca: comoMarca(m), duplicada: Boolean(opciones.duplicada) }
    }
  }

  return base
}

export function centroDeRuta(event: H3Event): ReturnType<typeof centroPorToken> {
  const token = String((event.context.params as Record<string, string> | undefined)?.centro ?? '')
  return token ? centroPorToken(token) : undefined
}
