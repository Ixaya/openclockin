/**
 * Documento canónico v1 del fichaje — **copia de referencia**, no la que guarda la marca.
 *
 * El hash de una marca lo calcula y lo guarda el libro en PHP
 * (`src/PunchCanonicalizer.php` y `docs/EVIDENCE.md` §3, `feat/punch-ledger` en `a68f39e`).
 * Aquí ya no se guarda nada, no se decide la hora y no se sella nada: la interfaz no tiene
 * estado propio, y este fichero no es una excepción.
 *
 * Existe por una razón deliberada: dejar escrito, al lado de la interfaz, **qué documento
 * se hashea**. `tests/canonico.test.mjs` lo ancla a un vector fijo producido por el libro, de
 * modo que si el contrato de `docs/API-CONTRACT.md` y la forma canónica se separan, la
 * suite lo dice el mismo día.
 */
import { createHash } from 'node:crypto'
import type { Origen, TipoMarca } from './contrato'

/** Versión del formato. Si cambia un byte del documento, cambia `canon`. */
export const CANON = 'openclockin/punch/v1'

/** Los seis tipos de la interfaz, con el nombre que usa el libro. */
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
 * Instante en la forma canónica del libro (`Y-m-d\TH:i:s.u\Z`). JavaScript sólo mide
 * milisegundos, así que los tres decimales restantes son ceros: se trunca, nunca se
 * inventa precisión.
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
 * Cadena JSON con todo lo no ASCII escapado (`\u00f3`), igual que `CanonicalJson` del
 * libro: los bytes no pueden depender del codificador ni de la plataforma.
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
 * JSON canónico del libro: claves ordenadas por bytes ascendentes, sin espacios, sin nada
 * que dependa de la base y **sin números**: un float serializado de otra forma produciría
 * otro hash, así que se rechaza en vez de formatearse.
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
 * Forma canónica del registro que se hashea: el documento v1 del libro, ni más ni menos.
 * Lo que no entra, y es deliberado: el motivo de una corrección (va en el documento
 * `openclockin/correction/v1`) y cualquier dato de la base.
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

/** SHA-256 del documento, en hex minúsculas: lo que el libro llama `record_hash`. */
export function hashDe(canonico: string): string {
  return createHash('sha256').update(canonico, 'utf8').digest('hex')
}
