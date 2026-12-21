/**
 * Suma de tramos del día: cuánto tiempo cuenta hoy, sin clasificar nada.
 *
 * La pantalla no calcula una jornada ni decide horas extra —eso es una afirmación jurídica y
 * está fuera de la v1—: suma los intervalos en los que el turno estaba contando, tal como los
 * dejó escritos el libro. Un tramo cuenta desde una marca que reanuda (`entrada`, vuelta de
 * comida, vuelta de pausa) hasta la que lo corta (`salida`, salida a comer, inicio de pausa).
 *
 * Si el turno sigue abierto, el último tramo se cuenta hasta el instante del **servidor** que
 * se le pase: la hora de la marca es la del servidor, nunca la del dispositivo.
 *
 * Las marcas que corrigen a otra no se suman: son la explicación de una marca, no tiempo.
 */
export interface MarcaParaSumar {
  tipo: string
  servidorUtc: string
  /** `punch_uid` de la marca corregida; en una corrección, no en la marca original. */
  corrigeA?: string | null
}

/** Marcas que abren un tramo que cuenta. */
const REANUDA = new Set(['entrada', 'comida_fin', 'pausa_fin'])
/** Marcas que cortan el tramo. */
const CORTA = new Set(['salida', 'comida_inicio', 'pausa_inicio'])

/**
 * Segundos que cuentan en el día, sumando sus tramos. Espera las marcas de **ese** día (quien
 * llama filtra por el día del centro); el orden de entrada no importa.
 */
export function segundosDeTramos(marcas: MarcaParaSumar[], ahoraUtc: string): number {
  const enOrden = marcas
    .filter((marca) => marca.corrigeA == null)
    .map((marca) => ({ tipo: marca.tipo, ms: Date.parse(marca.servidorUtc) }))
    .filter((marca) => Number.isFinite(marca.ms))
    .sort((uno, otro) => uno.ms - otro.ms)

  let desde: number | null = null
  let total = 0

  for (const marca of enOrden) {
    if (REANUDA.has(marca.tipo)) {
      if (desde === null) desde = marca.ms
    } else if (CORTA.has(marca.tipo) && desde !== null) {
      total += marca.ms - desde
      desde = null
    }
  }

  const ahora = Date.parse(ahoraUtc)
  if (desde !== null && Number.isFinite(ahora)) {
    total += Math.max(0, ahora - desde)
  }

  return Math.max(0, Math.round(total / 1000))
}
