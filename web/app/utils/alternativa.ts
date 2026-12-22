/**
 * Cola local del registro alternativo (STPS, Disposición Séptima, fracción VI).
 *
 * Es la pieza que hoy falta en el terminal: si no hay red, la marca no se pierde; se guarda
 * en el almacenamiento del propio aparato, con la hora del **último reloj de referencia
 * sincronizado** más el tiempo transcurrido, y queda marcada como `alternativo`.
 *
 * Reglas que no se negocian:
 *  · Sin referencia de tiempo no se captura. Un terminal que nunca ha hablado con el servidor
 *    no puede saber qué hora es; inventarla sería peor que no fichar. La referencia se guarda
 *    en el almacén del aparato al sincronizar, así que sobrevive a reinicios y cortes de
 *    energía (`rehidratar()`), y es la del **último** reloj de referencia sincronizado.
 *  · La hora de la marca es la de la referencia, no la de pared del aparato: si el reloj del
 *    terminal está desviado, `occurred_at` sigue siendo el instante bueno y el desvío se
 *    declara en `clock_offset_seconds`.
 *  · Cada evento lleva un `event_uid` (uuid) que es la clave de idempotencia en el servidor:
 *    reenviar la cola entera no crea una segunda marca.
 *  · La firma HMAC-SHA256 cubre los campos de captura; el servidor rechaza lo manipulado.
 *
 * Este módulo no habla con el DOM ni con `fetch`: recibe el almacén, el reloj y el transporte.
 * Así se puede probar la lógica de «sin red» sin navegador y el terminal sólo tiene que
 * enchufar `localStorage` y su `fetch`.
 */

export type TipoMarca =
  | 'entrada'
  | 'salida'
  | 'comida_inicio'
  | 'comida_fin'
  | 'pausa_inicio'
  | 'pausa_fin'

export interface EventoAlternativo {
  event_uid: string
  terminal_code: string
  worker_code: string
  site_code: string
  tipo: TipoMarca
  occurred_at: string
  captured_at: string
  clock_reference_at: string | null
  clock_offset_seconds: number
  source: 'kiosk' | 'file'
  signature: string
}

export interface RespuestaEnvio {
  incorporadas: string[]
  duplicadas: string[]
  rechazadas: Array<{ event_uid: string; motivo: string }>
}

export type Transporte = (cuerpo: { eventos: EventoAlternativo[] }) => Promise<RespuestaEnvio>

/** Lo mínimo de `Storage` que usa la cola: sirve `localStorage` y un mapa en las pruebas. */
export interface Almacen {
  getItem(clave: string): string | null
  setItem(clave: string, valor: string): void
}

/** Relojes inyectables: en el navegador son `Date.now` y `performance.now`. */
export interface Relojes {
  pared: () => number
  monotono: () => number
}

/**
 * Referencia de tiempo tal como queda escrita en el almacén del terminal, para poder fichar
 * después de un corte de energía. Guarda el instante del servidor y la hora de pared del
 * aparato en ese mismo momento: de los dos sale tanto la hora de la marca como su desvío.
 */
export interface ReferenciaDeReloj {
  version: 1
  referencia: string
  pared_ms: number
  monotono_ms: number
}

export interface DatosCaptura {
  terminal_code: string
  worker_code: string
  site_code: string
  tipo: TipoMarca
}

export const PREFIJO_FIRMA = 'openclockin/alternativa/v1'
export const CLAVE_COLA = 'openclockin.alternativa.v1'
export const CLAVE_REFERENCIA = 'openclockin.alternativa.referencia.v1'

/** Campos que entran en la firma, en el mismo orden que `Alternativa::CAMPOS_FIRMA` (PHP). */
export const CAMPOS_FIRMA = [
  'event_uid',
  'terminal_code',
  'worker_code',
  'site_code',
  'tipo',
  'occurred_at',
  'captured_at',
  'clock_reference_at',
  'clock_offset_seconds',
  'source'
] as const

export class SinReferenciaDeTiempo extends Error {
  constructor() {
    super(
      'Este terminal no tiene una referencia de tiempo sincronizada con el servidor. ' +
        'Conéctalo una vez antes de capturar marcas sin red: no se inventa la hora.'
    )
    this.name = 'SinReferenciaDeTiempo'
  }
}

/**
 * Reloj del terminal: la última hora del servidor más el tiempo transcurrido desde que se
 * sincronizó. La hora de pared del aparato no decide el instante de la marca; sólo se usa
 * para calcular y declarar su desvío.
 *
 * Hay dos formas de medir ese tiempo transcurrido y las dos son ciertas:
 *
 *  · **monótono** (terminal encendido): `performance.now`, inmune a que alguien mueva la hora
 *    del aparato. Es la forma normal mientras el proceso vive.
 *  · **pared** (tras un corte de energía): el contador monótono empieza de cero con el aparato,
 *    así que no sirve. Se usa la hora de pared descontando el desvío que ya tenía el aparato al
 *    sincronizarse: `referencia + (pared_ahora − pared_al_sincronizar)`. El desvío que se
 *    declara es el conocido en la sincronización, no uno inventado después.
 *
 * La referencia se escribe en el almacén del terminal al sincronizar (`CLAVE_REFERENCIA`) y se
 * rehidrata al arrancar: sin eso, un corte de energía dejaba al kiosko sin poder fichar.
 */
export class RelojDeReferencia {
  private readonly relojes: Relojes
  private readonly almacen: Almacen | null
  private referenciaMs: number | null = null
  private monotonoEnSincronizacion = 0
  private paredEnSincronizacion = 0
  private referenciaUtc: string | null = null
  private base: 'monotono' | 'pared' = 'monotono'

  constructor(relojes: Relojes, almacen: Almacen | null = null) {
    this.relojes = relojes
    this.almacen = almacen
  }

  /** `servidorUtc` es `servidor.ahoraUtc` de `/api/estado` (UTC con microsegundos). */
  sincronizar(servidorUtc: string): void {
    const parsed = Date.parse(servidorUtc)
    if (Number.isNaN(parsed)) {
      throw new Error(`instante del servidor inválido: ${servidorUtc}`)
    }
    this.referenciaMs = parsed
    this.referenciaUtc = canonico(new Date(parsed))
    this.monotonoEnSincronizacion = this.relojes.monotono()
    this.paredEnSincronizacion = this.relojes.pared()
    this.base = 'monotono'
    this.persistir()
  }

  /**
   * Recupera la última referencia escrita en el almacén del terminal. Se llama al arrancar,
   * después de un reinicio o de un corte de energía. Devuelve `false` si no había ninguna
   * (terminal que nunca se sincronizó) o si lo guardado no se puede creer.
   */
  rehidratar(): boolean {
    if (this.almacen === null) {
      return false
    }
    const crudo = this.almacen.getItem(CLAVE_REFERENCIA)
    if (crudo === null || crudo === '') {
      return false
    }

    let guardada: unknown
    try {
      guardada = JSON.parse(crudo)
    } catch {
      return false
    }
    if (!esReferenciaDeReloj(guardada)) {
      return false
    }

    this.referenciaMs = Date.parse(guardada.referencia)
    if (Number.isNaN(this.referenciaMs)) {
      this.referenciaMs = null

      return false
    }
    this.referenciaUtc = canonico(new Date(this.referenciaMs))
    this.paredEnSincronizacion = guardada.pared_ms
    this.monotonoEnSincronizacion = this.relojes.monotono()
    // El contador monótono no sobrevive al corte: el tiempo transcurrido se mide con la hora
    // de pared descontando el desvío que el aparato ya tenía al sincronizarse.
    this.base = 'pared'

    return true
  }

  get sincronizado(): boolean {
    return this.referenciaMs !== null
  }

  get referencia(): string | null {
    return this.referenciaUtc
  }

  /** De dónde viene la referencia viva: de esta sincronización o del almacén tras un corte. */
  get fuente(): 'sincronizacion' | 'almacen' | null {
    if (this.referenciaMs === null) {
      return null
    }

    return this.base === 'monotono' ? 'sincronizacion' : 'almacen'
  }

  /** El instante de la marca: referencia + tiempo transcurrido (monótono o de pared). */
  ahora(): Date {
    if (this.referenciaMs === null) {
      throw new SinReferenciaDeTiempo()
    }

    const transcurrido =
      this.base === 'monotono'
        ? this.relojes.monotono() - this.monotonoEnSincronizacion
        : this.relojes.pared() - this.paredEnSincronizacion

    return new Date(this.referenciaMs + transcurrido)
  }

  /** La hora de pared del aparato. Puede estar desviada: sólo sirve para declarar el desvío. */
  ahoraPared(): Date {
    return new Date(this.relojes.pared())
  }

  /** Desvío del reloj de pared frente a la referencia, en segundos (positivo = adelantado). */
  desvioSegundos(): number {
    return Math.round((this.relojes.pared() - this.ahora().getTime()) / 1000)
  }

  /**
   * Deja la referencia en el almacén del terminal. Si el almacén falla (sin cuota, de sólo
   * lectura) el terminal sigue fichando con la referencia en RAM: lo que se pierde es la
   * capacidad de sobrevivir a un corte de energía, no la marca en curso.
   */
  private persistir(): void {
    if (this.almacen === null || this.referenciaMs === null || this.referenciaUtc === null) {
      return
    }
    const guardada: ReferenciaDeReloj = {
      version: 1,
      referencia: this.referenciaUtc,
      pared_ms: this.paredEnSincronizacion,
      monotono_ms: this.monotonoEnSincronizacion
    }
    try {
      this.almacen.setItem(CLAVE_REFERENCIA, JSON.stringify(guardada))
    } catch {
      // Sin espacio o almacén no escribible: se conserva la referencia en memoria.
    }
  }
}

function esReferenciaDeReloj(valor: unknown): valor is ReferenciaDeReloj {
  if (typeof valor !== 'object' || valor === null) {
    return false
  }
  const registro = valor as Partial<ReferenciaDeReloj>

  return (
    registro.version === 1 &&
    typeof registro.referencia === 'string' &&
    Number.isFinite(registro.pared_ms) &&
    Number.isFinite(registro.monotono_ms)
  )
}

/**
 * Cola persistente de eventos alternativos. No borra nada al capturar; sólo quita de la cola
 * lo que el servidor confirma como incorporado o duplicado.
 */
export class ColaAlternativa {
  private readonly almacen: Almacen
  private readonly reloj: RelojDeReferencia
  private readonly opciones: { uuid?: () => string }

  constructor(almacen: Almacen, reloj: RelojDeReferencia, opciones: { uuid?: () => string } = {}) {
    this.almacen = almacen
    this.reloj = reloj
    this.opciones = opciones
  }

  eventos(): EventoAlternativo[] {
    const crudo = this.almacen.getItem(CLAVE_COLA)
    if (crudo === null || crudo === '') {
      return []
    }
    try {
      const decodificado: unknown = JSON.parse(crudo)

      return Array.isArray(decodificado) ? (decodificado as EventoAlternativo[]) : []
    } catch {
      // Una cola corrupta no se pisa a ciegas: se deja como está para que se pueda rescatar.
      return []
    }
  }

  pendientes(): number {
    return this.eventos().length
  }

  /**
   * Captura una marca sin red. Si no hay referencia de tiempo, lanza `SinReferenciaDeTiempo`
   * y no guarda nada.
   */
  async capturar(datos: DatosCaptura, clave: string): Promise<EventoAlternativo> {
    if (!this.reloj.sincronizado) {
      throw new SinReferenciaDeTiempo()
    }

    const evento: EventoAlternativo = {
      event_uid: (this.opciones.uuid ?? uuidV4)(),
      terminal_code: datos.terminal_code,
      worker_code: datos.worker_code,
      site_code: datos.site_code,
      tipo: datos.tipo,
      occurred_at: canonico(this.reloj.ahora()),
      captured_at: canonico(this.reloj.ahoraPared()),
      clock_reference_at: this.reloj.referencia,
      clock_offset_seconds: this.reloj.desvioSegundos(),
      source: 'kiosk',
      signature: ''
    }
    evento.signature = await firmarEvento(evento, clave)

    const cola = this.eventos()
    cola.push(evento)
    this.guardar(cola)

    return evento
  }

  /**
   * Entrega la cola por el transporte. Si el transporte falla (sin red), la cola queda
   * intacta y el error sube para que la pantalla diga «guardadas, se enviarán al volver».
   * Si el transporte contesta, sólo se quitan las incorporadas y las duplicadas; lo
   * rechazado se queda para que alguien lo mire.
   */
  async enviar(transporte: Transporte): Promise<RespuestaEnvio> {
    const eventos = this.eventos()
    if (eventos.length === 0) {
      return { incorporadas: [], duplicadas: [], rechazadas: [] }
    }

    const respuesta = await transporte({ eventos })
    const fuera = new Set([...(respuesta.incorporadas ?? []), ...(respuesta.duplicadas ?? [])])
    this.guardar(eventos.filter((evento) => !fuera.has(evento.event_uid)))

    return respuesta
  }

  /** La cola tal como se manda (sin el estado de la pantalla). */
  exportar(): { eventos: EventoAlternativo[] } {
    return { eventos: this.eventos() }
  }

  private guardar(eventos: EventoAlternativo[]): void {
    this.almacen.setItem(CLAVE_COLA, JSON.stringify(eventos))
  }
}

/**
 * Firma un evento. El mensaje es idéntico al de `Alternativa::firmar()`:
 * prefijo de versión y los campos en orden, unidos por `|`; `clock_reference_at` nulo va vacío.
 */
export async function firmarEvento(evento: EventoAlternativo, clave: string): Promise<string> {
  const mensaje = mensajeDeFirma(evento)
  const cripto = globalThis.crypto
  if (!cripto?.subtle) {
    throw new Error('Este navegador no ofrece WebCrypto: no se puede firmar el evento alternativo.')
  }
  const llave = await cripto.subtle.importKey(
    'raw',
    new TextEncoder().encode(clave),
    { name: 'HMAC', hash: 'SHA-256' },
    false,
    ['sign']
  )
  const firma = await cripto.subtle.sign('HMAC', llave, new TextEncoder().encode(mensaje))

  return [...new Uint8Array(firma)].map((b) => b.toString(16).padStart(2, '0')).join('')
}

/** El mensaje exacto que se firma. Exportado para que las pruebas puedan comprobarlo. */
export function mensajeDeFirma(evento: EventoAlternativo): string {
  return [
    PREFIJO_FIRMA,
    ...CAMPOS_FIRMA.map((campo) => {
      const valor = evento[campo]
      if (campo === 'clock_offset_seconds') {
        return String(Math.trunc(Number(valor)))
      }
      if (valor === null || valor === undefined) {
        return ''
      }

      return String(valor)
    })
  ].join('|')
}

/** UTC con seis decimales, el formato canónico del producto. */
export function canonico(instante: Date): string {
  return instante.toISOString().replace(/\.(\d{3})Z$/, '.$1000Z')
}

function uuidV4(): string {
  const cripto = globalThis.crypto
  if (cripto?.randomUUID) {
    return cripto.randomUUID()
  }
  // Reserva para contextos sin `randomUUID` (navegadores antiguos): no es criptográfico,
  // pero el identificador sólo tiene que ser único dentro del terminal.
  return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
    const r = (Math.random() * 16) | 0
    const v = c === 'x' ? r : (r & 0x3) | 0x8

    return v.toString(16)
  })
}
