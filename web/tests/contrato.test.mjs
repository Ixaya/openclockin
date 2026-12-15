/**
 * Lo que esta capa sí decide, y por eso se prueba aparte: cómo se lee la forma del contrato
 * y cómo se traduce la `Location` del API a una ruta de la interfaz.
 *
 * Nada de esto inventa estado: comprueba que un estado incompleto se rechaza en vez de
 * pintarse, y que `/panel` (la portada de PHP) se sigue como `/fichar` (la de esta interfaz).
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { motivoDeForma } from '../server/utils/contrato.ts'
import { rutaEquivalente } from '../server/utils/api-php.ts'

const ESTADO_MINIMO = {
  acciones: { principal: null, secundarias: [] },
  centro: null,
  confirmacion: null,
  formulario: { csrf: 'x', idem: 'y', destino: '/fichar' },
  modo: 'web',
  periodo: [],
  sellado: { activo: false, enCola: 0 },
  servidor: { ahoraUtc: '2026-12-15T01:00:00.000000Z', zona: 'America/Mexico_City', dia: '2026-12-15' },
  trabajador: null,
  turno: null,
  ultima: null
}

test('un estado con las claves del contrato se acepta', () => {
  assert.equal(motivoDeForma(ESTADO_MINIMO), null)
})

test('cuenta viaja cuando hay sesión y es opcional para un API anterior', () => {
  // G10: la interfaz necesita saber si hay sesión para no confundir «no hay sesión» con
  // «esta cuenta no ficha». Un API que aún no manda `cuenta` no se rechaza por eso.
  assert.equal(motivoDeForma({ ...ESTADO_MINIMO, cuenta: null }), null)
  assert.equal(motivoDeForma({ ...ESTADO_MINIMO, cuenta: { codigo: 'admin', rol: 'admin' } }), null)
})

test('si falta una clave del contrato se dice cuál, en vez de pintar un hueco', () => {
  const { formulario, ...sinFormulario } = ESTADO_MINIMO
  const motivo = motivoDeForma(sinFormulario)
  assert.match(motivo, /formulario/)
  assert.match(motivo, /faltan claves/)
})

test('un estado sin la hora del servidor no sirve para pintar nada', () => {
  const roto = { ...ESTADO_MINIMO, servidor: { zona: 'America/Mexico_City', dia: '2026-12-15' } }
  assert.match(motivoDeForma(roto), /hora y la zona del servidor/)
})

test('lo que no es un objeto de estado se rechaza', () => {
  assert.match(motivoDeForma(null), /no devolvió un objeto de estado/)
  assert.match(motivoDeForma('<html>error</html>'), /no devolvió un objeto de estado/)
  assert.match(motivoDeForma([]), /no devolvió un objeto de estado/)
})

test('la portada de PHP (/panel) se sigue como el fichaje de la interfaz', () => {
  assert.equal(rutaEquivalente('/panel'), '/fichar')
})

test('la confirmación y los errores del API se siguen tal cual', () => {
  assert.equal(rutaEquivalente('/fichar?marca=abc&duplicada=1'), '/fichar?marca=abc&duplicada=1')
  assert.equal(rutaEquivalente('/entrar?error=credenciales'), '/entrar?error=credenciales')
  assert.equal(rutaEquivalente('/entrar?motivo=sesion'), '/entrar?motivo=sesion')
})
