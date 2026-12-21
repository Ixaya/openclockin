/**
 * Pruebas de la suma de tramos del día: es lógica pura y no necesita PostgreSQL ni el API.
 *
 *   node --test tests/jornada.test.mjs
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { segundosDeTramos } from '../app/utils/jornada.ts'

const marca = (tipo, hora, extra = {}) => ({
  tipo,
  servidorUtc: `2026-12-21T${hora}:00.000Z`,
  ...extra
})

const AHORA = '2026-12-21T18:30:00.000Z'

test('un turno cerrado con comida suma sólo lo trabajado', () => {
  const marcas = [
    marca('entrada', '09:00'),
    marca('comida_inicio', '13:00'),
    marca('comida_fin', '14:00'),
    marca('salida', '18:00')
  ]
  // 09–13 y 14–18: ocho horas, la comida fuera.
  assert.equal(segundosDeTramos(marcas, AHORA), 8 * 3600)
})

test('un turno abierto suma hasta la hora del servidor', () => {
  const marcas = [marca('entrada', '09:00')]
  assert.equal(segundosDeTramos(marcas, '2026-12-21T10:30:00.000Z'), 90 * 60)
})

test('en comida, el tramo abierto se para en la marca de la comida', () => {
  const marcas = [marca('entrada', '09:00'), marca('comida_inicio', '13:00')]
  assert.equal(segundosDeTramos(marcas, '2026-12-21T13:30:00.000Z'), 4 * 3600)
})

test('las pausas tampoco suman', () => {
  const marcas = [
    marca('entrada', '09:00'),
    marca('pausa_inicio', '10:00'),
    marca('pausa_fin', '10:15'),
    marca('salida', '11:00')
  ]
  assert.equal(segundosDeTramos(marcas, '2026-12-21T12:00:00.000Z'), 105 * 60)
})

test('una corrección no es tiempo: se ignora y no abre ni corta nada', () => {
  const marcas = [
    marca('entrada', '09:00'),
    marca('salida', '18:00'),
    marca('entrada', '11:00', { corrigeA: 'marca-anterior' })
  ]
  assert.equal(segundosDeTramos(marcas, AHORA), 9 * 3600)
})

test('las marcas desordenadas dan el mismo total que en orden', () => {
  const marcas = [marca('salida', '18:00'), marca('entrada', '09:00')]
  assert.equal(segundosDeTramos(marcas, AHORA), 9 * 3600)
})

test('sin marcas no hay tiempo negativo ni inventado', () => {
  assert.equal(segundosDeTramos([], AHORA), 0)
})

test('una marca en el futuro no resta: el tramo vale cero', () => {
  const marcas = [marca('entrada', '22:00')]
  assert.equal(segundosDeTramos(marcas, '2026-12-21T10:00:00.000Z'), 0)
})
