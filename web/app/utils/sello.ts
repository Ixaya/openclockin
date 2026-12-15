/**
 * Cómo se llama lo que pasó con el sello, en un solo sitio.
 *
 * Tres casos y ninguno más:
 *  - `en_cola`: el API todavía no ha sellado la marca.
 *  - `pruebas`: hay token, pero lo emitió el transporte de pruebas (la TSA local), no un PSC
 *    acreditado. El API lo dice con `sellado.activo = false`: sin PSC contratado, cualquier
 *    token que exista es de pruebas.
 *  - `sellada`: token de un PSC de verdad.
 *
 * «Sellada» a secas no se dice en los dos primeros casos: es la palabra que convierte un
 * token de pruebas en una promesa que el producto no puede cumplir.
 */
import type { Sello } from '~~/server/utils/contrato'

export type EstadoSelloMostrado = 'en_cola' | 'pruebas' | 'sellada'

export function selloMostrado(
  sello: Pick<Sello, 'estado'>,
  selladoActivo: boolean
): EstadoSelloMostrado {
  if (sello.estado === 'en_cola') return 'en_cola'
  return selladoActivo ? 'sellada' : 'pruebas'
}

/**
 * El texto del sello de pruebas. Es literal y vinculante: lo fija la tarjeta del demo y no
 * cambia por pantalla. Dice las dos cosas que importan —quién lo emitió y qué acredita— y
 * la que no se puede callar: que no es una constancia NOM-151.
 */
export const TEXTO_SELLO_DE_PRUEBAS =
  'Sello de pruebas: lo emitió el transporte de pruebas de OpenClockIn, no un prestador de ' +
  'servicios de certificación acreditado. Acredita que este registro existía en ese instante y ' +
  'no se alteró después; no es una constancia NOM-151.'
