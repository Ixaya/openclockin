/**
 * Dominio de fichaje — adaptador de referencia.
 *
 * Esta capa existe para que la interfaz se pueda probar de punta a punta sin el
 * servidor PHP todavía. Guarda en memoria, dentro de un solo proceso, y NO es la
 * base de datos del producto: el modelo append-only real vive en PostgreSQL y está en
 * `feat/punch-ledger` (backend-dev, commit a68f39e). El contrato que consume la
 * interfaz está en `docs/API-CONTRACT.md`, y la forma canónica del hash **no** se
 * define aquí: se replica del ledger (ver `registroCanonico()`).
 *
 * Reglas que sí se respetan aquí, porque son de producto y no de pila:
 *  · La hora que manda es la del servidor, en UTC. La del dispositivo no entra.
 *  · Una marca no se edita ni se borra: una corrección es OTRA marca enlazada.
 *  · Sin sello del PSC no se dice «sellada»: se dice «en cola de sellado».
 */
import { createHash, randomBytes, randomUUID } from 'node:crypto'

export const TIPOS = [
  'entrada',
  'salida',
  'comida_inicio',
  'comida_fin',
  'pausa_inicio',
  'pausa_fin'
] as const

export type TipoMarca = (typeof TIPOS)[number]
export type Origen = 'web' | 'terminal'
export type EstadoSello = 'sellada' | 'en_cola'

export interface Sello {
  estado: EstadoSello
  /** serialNumber del TSTInfo (RFC 3161). Ausente mientras está en cola. */
  folio?: string
  /** OID de política del PSC. */
  politica?: string
  /** genTime: desde cuándo existe el mensaje (A.5.2). */
  selloUtc?: string
  /** TimeStampToken CMS en base64, tal cual, sin reescribirlo (A.4.1). */
  token?: string
  intentos: number
}

export interface Marca {
  id: string
  trabajadorId: string
  centroId: string
  tipo: TipoMarca
  origen: Origen
  /** Instante del servidor, ISO 8601 en UTC. */
  servidorUtc: string
  /** SHA-256 del registro canónico, hex. */
  hash: string
  sello: Sello
  /** Si esta marca es una corrección, la marca que corrige. */
  corrigeA?: string
  autorCorreccion?: string
  motivoCorreccion?: string
}

export interface Trabajador {
  id: string
  /** Código estable del trabajador. Es el `worker_code` que entra en el hash. */
  codigo: string
  nombre: string
  centroId: string
  /** SHA-256 del PIN. Nunca se guarda el PIN en claro. */
  pinHash: string
  /** UID de la tarjeta del centro (lector de teclado). */
  tarjetaId: string
}

export interface Centro {
  id: string
  /** Código estable del centro. Es el `site_code` que entra en el hash. */
  codigo: string
  nombre: string
  /** Zona horaria del centro: fija el día de trabajo (`shift_date`). */
  zona: string
  /** Segmento del enlace/QR de la terminal. */
  token: string
}

interface Store {
  centros: Map<string, Centro>
  trabajadores: Map<string, Trabajador>
  marcas: Marca[]
  /** Clave: trabajadorId|idem → id de marca. Corta el doble envío. */
  idempotencia: Map<string, string>
  selladoActivo: boolean
  /** Contador de la cola de sellado (intentos fallidos por marca). */
  colaSellado: number
}

export const ETIQUETA: Record<TipoMarca, string> = {
  entrada: 'entrada',
  salida: 'salida',
  comida_inicio: 'inicio de comida',
  comida_fin: 'fin de comida',
  pausa_inicio: 'inicio de pausa',
  pausa_fin: 'fin de pausa'
}

/* ------------------------------------------------------------------ tiempo */

/** Desfase en minutos de una zona respecto a UTC en un instante dado. */
function desfaseMinutos(zona: string, instante: Date): number {
  const partes = new Intl.DateTimeFormat('en-US', {
    timeZone: zona,
    hour12: false,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit'
  })
    .formatToParts(instante)
    .reduce<Record<string, string>>((acc, p) => {
      if (p.type !== 'literal') acc[p.type] = p.value
      return acc
    }, {})
  const comoUtc = Date.UTC(
    Number(partes.year),
    Number(partes.month) - 1,
    Number(partes.day),
    Number(partes.hour) % 24,
    Number(partes.minute),
    Number(partes.second)
  )
  return Math.round((comoUtc - instante.getTime()) / 60000)
}

/** Instante UTC de una hora de reloj de pared en la zona del centro. */
export function localAUtc(
  zona: string,
  anio: number,
  mes: number,
  dia: number,
  hora: number,
  minuto = 0
): Date {
  const ingenuo = Date.UTC(anio, mes - 1, dia, hora, minuto)
  let t = ingenuo
  for (let i = 0; i < 2; i += 1) {
    t = ingenuo - desfaseMinutos(zona, new Date(t)) * 60000
  }
  return new Date(t)
}

/** Día de calendario (YYYY-MM-DD) en la zona del centro. */
export function diaLocal(zona: string, instante: Date): string {
  const f = new Intl.DateTimeFormat('es-MX', {
    timeZone: zona,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  })
  const p = f.formatToParts(instante).reduce<Record<string, string>>((acc, x) => {
    if (x.type !== 'literal') acc[x.type] = x.value
    return acc
  }, {})
  return `${p.year}-${p.month}-${p.day}`
}

/* ------------------------------------------------------------------ sellado */

/**
 * PSC simulado. NO es un sellado real: sin PSC contratado no hay constancia
 * válida (SCOPE §2). Cuando el sellado está caído, la marca se guarda igual y
 * queda en cola — que es lo que la interfaz tiene que decir sin adornos.
 */
function sellar(hash: string, activo: boolean, intentos = 1): Sello {
  if (!activo) return { estado: 'en_cola', intentos }
  return {
    estado: 'sellada',
    folio: randomBytes(8).toString('hex'),
    politica: '1.3.6.1.4.1.99999.1.1',
    selloUtc: new Date().toISOString(),
    // CMS de referencia: aquí iría el TimeStampToken DER tal cual (A.4.1).
    token: Buffer.from(`referencia:${hash}`, 'utf8').toString('base64'),
    intentos
  }
}

/* --------------------------------------------------------------- canónica */

/**
 * Documento canónico v1 del registro. **No se define aquí**: la especificación es
 * del ledger aprobado (`feat/punch-ledger`, commit a68f39e), en
 * `src/PunchCanonicalizer.php` y `docs/EVIDENCE.md` §3. Esto es la réplica de la
 * misma serialización, para que el hash que pinta la confirmación sea el que el
 * ledger guardaría para la misma marca. Si cambia una coma, cambia `canon`.
 */
export const CANON = 'openclockin/punch/v1'

/** Los seis tipos de la interfaz, con el nombre que usa el ledger. */
export const KIND: Record<TipoMarca, string> = {
  entrada: 'in',
  salida: 'out',
  comida_inicio: 'meal_start',
  comida_fin: 'meal_end',
  pausa_inicio: 'break_start',
  pausa_fin: 'break_end'
}

/** Los nueve campos del documento, con el nombre que tienen en el JSON hasheado. */
export interface DocumentoCanonico {
  kind: string
  /** `Y-m-d\TH:i:s.u\Z`: UTC y siempre seis decimales. */
  occurredAt: string
  origin: Origen
  /** uuid v4 generado por la aplicación: entra en el hash, no es una secuencia. */
  punchUid: string
  /** Día de trabajo en la zona del centro. */
  shiftDate: string
  siteCode: string
  /** uid de la marca que esta corrige; `null` si no es corrección. */
  supersedes: string | null
  workerCode: string
}

/**
 * Instante en la forma canónica del ledger (`Y-m-d\TH:i:s.u\Z`). JavaScript sólo
 * mide milisegundos, así que los tres decimales restantes son ceros: se trunca,
 * nunca se inventa precisión.
 */
export function instanteCanonico(instante: Date | string): string {
  const fecha = instante instanceof Date ? instante : new Date(instante)
  if (Number.isNaN(fecha.getTime())) {
    throw new TypeError(`instante no válido: ${String(instante)}`)
  }
  return fecha.toISOString().replace(/\.(\d{3})Z$/, '.$1000Z')
}

const ESCAPE_CORTO: Record<string, string> = {
  '\b': '\\b',
  '\t': '\\t',
  '\n': '\\n',
  '\f': '\\f',
  '\r': '\\r'
}

function unidadUtf16(punto: number): string {
  return `\\u${punto.toString(16).padStart(4, '0')}`
}

/**
 * Cadena JSON con todo lo no ASCII escapado (`\u00f3`), igual que `CanonicalJson`
 * del ledger: los bytes no pueden depender del codificador ni de la plataforma.
 */
function cadenaCanonica(texto: string): string {
  let salida = ''
  for (const caracter of texto) {
    const punto = caracter.codePointAt(0) as number
    if (caracter === '"') salida += '\\"'
    else if (caracter === '\\') salida += '\\\\'
    else if (ESCAPE_CORTO[caracter]) salida += ESCAPE_CORTO[caracter]
    else if (punto < 0x20) salida += unidadUtf16(punto)
    else if (punto > 0x7e) {
      if (punto > 0xffff) {
        const par = punto - 0x10000
        salida += unidadUtf16(0xd800 + (par >> 10)) + unidadUtf16(0xdc00 + (par & 0x3ff))
      } else salida += unidadUtf16(punto)
    } else salida += caracter
  }
  return `"${salida}"`
}

/**
 * JSON canónico del ledger: claves ordenadas por bytes ascendentes, sin espacios,
 * sin nada que dependa de la base y **sin números**: un float serializado de otra
 * forma produciría otro hash, así que se rechaza en vez de formatearse.
 */
export function jsonCanonico(documento: Record<string, string | null>): string {
  const partes = Object.keys(documento)
    .sort()
    .map((clave) => {
      const valor = documento[clave]
      if (valor === null) return `${JSON.stringify(clave)}:null`
      if (typeof valor !== 'string') {
        throw new TypeError(`El documento canónico no admite ${typeof valor} (clave "${clave}")`)
      }
      return `${JSON.stringify(clave)}:${cadenaCanonica(valor)}`
    })
  return `{${partes.join(',')}}`
}

/**
 * Forma canónica del registro que se hashea: el documento v1 del ledger, ni más ni
 * menos. Lo que no entra, y es deliberado: el motivo de la corrección (va en el
 * documento `openclockin/correction/v1` del ledger) y cualquier dato de la base.
 */
export function registroCanonico(doc: DocumentoCanonico): string {
  return jsonCanonico({
    canon: CANON,
    kind: doc.kind,
    occurred_at: doc.occurredAt,
    origin: doc.origin,
    punch_uid: doc.punchUid,
    shift_date: doc.shiftDate,
    site_code: doc.siteCode,
    supersedes: doc.supersedes,
    worker_code: doc.workerCode
  })
}

export function hashDe(canonico: string): string {
  return createHash('sha256').update(canonico, 'utf8').digest('hex')
}

/* ------------------------------------------------------------------ store */

function pinHash(pin: string): string {
  return createHash('sha256').update(`openclockin:${pin}`, 'utf8').digest('hex')
}

function crearStore(): Store {
  const zona = 'America/Mexico_City'
  const centro: Centro = {
    id: 'c-sucursal-centro',
    codigo: 'CDMX-01',
    nombre: 'Sucursal Centro',
    zona,
    token: 'sucursal-centro'
  }
  const trabajadores: Trabajador[] = [
    {
      id: 't-ana',
      codigo: 'EMP-001',
      nombre: 'Ana Belén Ruiz',
      centroId: centro.id,
      pinHash: pinHash('1234'),
      tarjetaId: 'TAR-7F21'
    },
    {
      id: 't-omar',
      codigo: 'EMP-002',
      nombre: 'Omar Cano',
      centroId: centro.id,
      pinHash: pinHash('2468'),
      tarjetaId: 'TAR-1C04'
    }
  ]
  const ahora = new Date()
  const hoy = diaLocal(zona, ahora)
  const [anio, mes, dia] = hoy.split('-').map(Number) as [number, number, number]
  const ayer = new Date(Date.UTC(anio, mes - 1, dia) - 86400000)
  const ayerLocal = diaLocal(zona, ayer)
  const [aA, aM, aD] = ayerLocal.split('-').map(Number) as [number, number, number]

  const marcas: Marca[] = []
  const codigoDe = (trabajadorId: string): string => {
    const encontrado = trabajadores.find((x) => x.id === trabajadorId)
    if (!encontrado) throw new Error(`trabajador desconocido: ${trabajadorId}`)
    return encontrado.codigo
  }
  const añadir = (
    trabajadorId: string,
    tipo: TipoMarca,
    cuando: Date,
    extra: Partial<Pick<Marca, 'corrigeA' | 'autorCorreccion' | 'motivoCorreccion'>> = {}
  ): Marca => {
    // El uid lo genera la aplicación (uuid v4): entra en el hash, así que no puede
    // depender de la base ni ser una secuencia.
    const id = randomUUID()
    const base = {
      trabajadorId,
      centroId: centro.id,
      tipo,
      origen: 'web' as Origen,
      servidorUtc: cuando.toISOString(),
      ...extra
    }
    const hash = hashDe(
      registroCanonico({
        kind: KIND[tipo],
        occurredAt: instanteCanonico(cuando),
        origin: base.origen,
        punchUid: id,
        shiftDate: diaLocal(centro.zona, cuando),
        siteCode: centro.codigo,
        supersedes: extra.corrigeA ?? null,
        workerCode: codigoDe(trabajadorId)
      })
    )
    const marca: Marca = { id, ...base, hash, sello: sellar(hash, true) }
    marcas.push(marca)
    return marca
  }

  // Ayer: turno completo, con una entrada que el trabajador olvidó fichar y que
  // el supervisor corrigió después. La marca original NO se toca.
  añadir('t-ana', 'entrada', localAUtc(zona, aA, aM, aD, 7, 58))
  añadir('t-ana', 'salida', localAUtc(zona, aA, aM, aD, 17, 4))
  const primeraAyer = marcas[0]!
  añadir('t-ana', 'entrada', localAUtc(zona, aA, aM, aD, 8, 2), {
    corrigeA: primeraAyer.id,
    autorCorreccion: 'Supervisora N. Ríos',
    motivoCorreccion: 'Olvidó fichar la entrada; reportó a las 08:02 con la jefa de piso.'
  })

  // Hoy: turno abierto con la comida ya tomada. Se ancla a «ahora» para que la
  // demostración sea coherente a cualquier hora a la que se arranque.
  const t = ahora.getTime()
  const minutos = (n: number): Date => new Date(t - n * 60_000)
  añadir('t-ana', 'entrada', minutos(4 * 60 + 50))
  añadir('t-ana', 'comida_inicio', minutos(80))
  añadir('t-ana', 'comida_fin', minutos(42))

  return {
    centros: new Map([[centro.token, centro], [centro.id, centro]]),
    trabajadores: new Map(trabajadores.map((t) => [t.id, t])),
    marcas,
    idempotencia: new Map(),
    selladoActivo: true,
    colaSellado: 0
  }
}

const global = globalThis as typeof globalThis & { __openclockinStore?: Store }

export function store(): Store {
  if (!global.__openclockinStore) global.__openclockinStore = crearStore()
  return global.__openclockinStore
}

/* ---------------------------------------------------------------- lectura */

export function centros(): Centro[] {
  return [...new Set(store().centros.values())]
}

export function centroPorToken(token: string): Centro | undefined {
  return store().centros.get(token)
}

/** Centro por su id interno (para resolver su `codigo` y su zona al fichar). */
export function centroPorId(id: string): Centro | undefined {
  return centros().find((c) => c.id === id)
}

export function trabajador(id: string): Trabajador | undefined {
  return store().trabajadores.get(id)
}

export function marcaPorId(id: string): Marca | undefined {
  return store().marcas.find((m) => m.id === id)
}

/** Marcas del trabajador, la más reciente primero. */
export function marcasDe(trabajadorId: string): Marca[] {
  return store()
    .marcas.filter((m) => m.trabajadorId === trabajadorId)
    .sort((a, b) => b.servidorUtc.localeCompare(a.servidorUtc))
}

export interface TramoTrabajo {
  inicioUtc: string
  trabajadoSeg: number
  enComida: boolean
  enPausa: boolean
}

/** Tiempo efectivamente trabajado desde la entrada que abrió el turno. */
export function tramoAbierto(trabajadorId: string, ahora: Date): TramoTrabajo | null {
  const todas = marcasDe(trabajadorId).slice().reverse() // cronológico
  let inicioEntrada: Marca | undefined
  for (let i = todas.length - 1; i >= 0; i -= 1) {
    const m = todas[i]!
    if (m.corrigeA) continue
    if (m.tipo === 'entrada') {
      inicioEntrada = m
      break
    }
  }
  if (!inicioEntrada) return null

  const desdeInicio = todas.filter(
    (m) => !m.corrigeA && Date.parse(m.servidorUtc) >= Date.parse(inicioEntrada!.servidorUtc)
  )
  const ultima = desdeInicio[desdeInicio.length - 1]
  if (!ultima) return null
  const abierto = ['entrada', 'comida_fin', 'pausa_fin'].includes(ultima.tipo)
  const enComida = ultima.tipo === 'comida_inicio'
  const enPausa = ultima.tipo === 'pausa_inicio'
  if (!abierto && !enComida && !enPausa) return null

  let trabajado = 0
  let desde: number | null = Date.parse(inicioEntrada.servidorUtc)
  for (const m of desdeInicio) {
    const t = Date.parse(m.servidorUtc)
    if (m.tipo === 'comida_inicio' || m.tipo === 'pausa_inicio') {
      if (desde !== null) {
        trabajado += t - desde
        desde = null
      }
    } else if (m.tipo === 'comida_fin' || m.tipo === 'pausa_fin') {
      desde = t
    }
  }
  // En pausa o en comida no se acumula: sólo suma si el turno está corriendo.
  if (desde !== null && abierto) trabajado += Math.max(0, ahora.getTime() - desde)

  return {
    inicioUtc: inicioEntrada.servidorUtc,
    trabajadoSeg: Math.max(0, Math.round(trabajado / 1000)),
    enComida,
    enPausa
  }
}

/** Última marca del trabajador (sin contar correcciones). */
export function ultimaMarca(trabajadorId: string): Marca | undefined {
  return marcasDe(trabajadorId).find((m) => !m.corrigeA)
}

/* --------------------------------------------------------------- escritura */

export interface EntradaRegistro {
  trabajadorId: string
  centroId: string
  tipo: TipoMarca
  origen: Origen
  idem?: string
  ahora?: Date
}

/** Ventana anti doble envío: misma persona, mismo tipo, menos de 60 s. */
const VENTANA_DUPLICADO_MS = 60_000

export function registrarMarca(entrada: EntradaRegistro): { marca: Marca; duplicada: boolean } {
  const s = store()
  const claveIdem = entrada.idem ? `${entrada.trabajadorId}|${entrada.idem}` : ''

  if (claveIdem) {
    const previo = s.idempotencia.get(claveIdem)
    const marca = previo ? s.marcas.find((m) => m.id === previo) : undefined
    if (marca) return { marca, duplicada: true }
  }

  const ahora = entrada.ahora ?? new Date()
  const reciente = marcasDe(entrada.trabajadorId).find(
    (m) =>
      !m.corrigeA &&
      m.tipo === entrada.tipo &&
      ahora.getTime() - Date.parse(m.servidorUtc) < VENTANA_DUPLICADO_MS &&
      ahora.getTime() >= Date.parse(m.servidorUtc)
  )
  if (reciente) {
    if (claveIdem) s.idempotencia.set(claveIdem, reciente.id)
    return { marca: reciente, duplicada: true }
  }

  const quien = trabajador(entrada.trabajadorId)
  const sitio = centroPorId(entrada.centroId)
  if (!quien || !sitio) {
    throw new Error(
      `fichaje sin trabajador o centro: ${entrada.trabajadorId} / ${entrada.centroId}`
    )
  }

  // El uid lo genera la aplicación (uuid v4): entra en el hash.
  const id = randomUUID()
  const base = {
    trabajadorId: entrada.trabajadorId,
    centroId: entrada.centroId,
    tipo: entrada.tipo,
    origen: entrada.origen,
    servidorUtc: ahora.toISOString()
  }
  const hash = hashDe(
    registroCanonico({
      kind: KIND[entrada.tipo],
      occurredAt: instanteCanonico(ahora),
      origin: entrada.origen,
      punchUid: id,
      shiftDate: diaLocal(sitio.zona, ahora),
      siteCode: sitio.codigo,
      supersedes: null,
      workerCode: quien.codigo
    })
  )
  const marca: Marca = {
    id,
    ...base,
    hash,
    sello: sellar(hash, s.selladoActivo)
  }
  s.marcas.push(marca)
  if (s.selladoActivo === false) s.colaSellado += 1
  if (claveIdem) s.idempotencia.set(claveIdem, marca.id)
  return { marca, duplicada: false }
}

/** Operación de PSC simulado: al volver el servicio, la cola se vacía. */
export function estadoSellado(activo?: boolean): boolean {
  const s = store()
  if (typeof activo === 'boolean') {
    s.selladoActivo = activo
    if (activo) {
      for (const m of s.marcas) {
        if (m.sello.estado === 'en_cola') {
          m.sello = sellar(m.hash, true, m.sello.intentos)
        }
      }
      s.colaSellado = 0
    }
  }
  return s.selladoActivo
}
