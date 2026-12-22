/**
 * Pruebas de la cola local del registro alternativo (sin navegador, sin red y sin PostgreSQL).
 *
 *   node --test tests/alternativa.test.mjs
 *
 * Lo que se mide es la parte que de verdad se pierde cuando no hay red: que la marca quede
 * guardada en el almacén del terminal, con la hora de la referencia y no la del reloj de
 * pared, firmada, y que un envío fallido no borre nada.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHmac } from 'node:crypto'

import {
  CLAVE_COLA,
  ColaAlternativa,
  RelojDeReferencia,
  SinReferenciaDeTiempo,
  canonico,
  mensajeDeFirma
} from '../app/utils/alternativa.ts'

const CLAVE = 'clave-de-prueba-de-alternativos'
const SERVIDOR = '2026-12-22T18:00:00.000000Z'
const BASE_MS = Date.parse(SERVIDOR)

class AlmacenEnMemoria {
  constructor() {
    this.datos = new Map()
  }

  getItem(clave) {
    return this.datos.has(clave) ? this.datos.get(clave) : null
  }

  setItem(clave, valor) {
    this.datos.set(clave, valor)
  }
}

/** Reloj de un terminal con 10 minutos de adelanto en la hora de pared. */
function terminal({ adelantoSegundos = 600, arranqueMonotono = 1000 } = {}) {
  const estado = { monotono: arranqueMonotono }
  const reloj = new RelojDeReferencia({
    pared: () => BASE_MS + adelantoSegundos * 1000 + (estado.monotono - arranqueMonotono),
    monotono: () => estado.monotono
  })
  reloj.sincronizar(SERVIDOR)

  return { reloj, estado }
}

function contadorUuids() {
  let n = 0

  return () => `00000000-0000-4000-8000-${String(++n).padStart(12, '0')}`
}

test('sin referencia de tiempo no se captura: no se inventa la hora', async () => {
  const reloj = new RelojDeReferencia({ pared: Date.now, monotono: () => 0 })
  const cola = new ColaAlternativa(new AlmacenEnMemoria(), reloj)

  await assert.rejects(
    () =>
      cola.capturar(
        { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo: 'entrada' },
        CLAVE
      ),
    SinReferenciaDeTiempo
  )
  assert.equal(cola.pendientes(), 0)
})

test('5 marcas sin red quedan en el almacén con la hora de la referencia y su desvío', async () => {
  const almacen = new AlmacenEnMemoria()
  const { reloj, estado } = terminal()
  const cola = new ColaAlternativa(almacen, reloj, { uuid: contadorUuids() })

  const tipos = ['entrada', 'comida_inicio', 'comida_fin', 'pausa_inicio', 'salida']
  for (const tipo of tipos) {
    estado.monotono += 60_000
    await cola.capturar(
      { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo },
      CLAVE
    )
  }

  const eventos = cola.eventos()
  assert.equal(eventos.length, 5, 'las 5 marcas tienen que estar en el almacén del terminal')
  assert.equal(almacen.getItem(CLAVE_COLA) !== null, true, 'la cola se persiste, no vive en memoria')

  assert.equal(eventos[0].occurred_at, '2026-12-22T18:01:00.000000Z', 'hora de la referencia + 1 min')
  assert.equal(eventos[4].occurred_at, '2026-12-22T18:05:00.000000Z', 'la quinta, 5 min después')
  assert.equal(eventos[0].clock_offset_seconds, 600, 'el desvío declarado del reloj es +600 s')
  assert.equal(eventos[0].captured_at, '2026-12-22T18:11:00.000000Z', 'la hora de pared sí está desviada')
  assert.equal(eventos[0].clock_reference_at, SERVIDOR)
  assert.match(eventos[0].event_uid, /^[0-9a-f-]{36}$/)
  assert.match(eventos[0].signature, /^[0-9a-f]{64}$/)
})

test('la firma es el HMAC-SHA256 del mensaje versionado que verifica el servidor', async () => {
  const { reloj } = terminal()
  const cola = new ColaAlternativa(new AlmacenEnMemoria(), reloj, { uuid: contadorUuids() })
  const evento = await cola.capturar(
    { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo: 'entrada' },
    CLAVE
  )

  const esperada = createHmac('sha256', CLAVE).update(mensajeDeFirma(evento)).digest('hex')
  assert.equal(evento.signature, esperada)
  assert.equal(
    mensajeDeFirma(evento),
    [
      'openclockin/alternativa/v1',
      evento.event_uid,
      'CDMX-01',
      'EMP-001',
      'CDMX-01',
      'entrada',
      '2026-12-22T18:00:00.000000Z',
      '2026-12-22T18:10:00.000000Z',
      SERVIDOR,
      '600',
      'kiosk'
    ].join('|')
  )
})

test('si el transporte falla, la cola no se toca', async () => {
  const { reloj, estado } = terminal()
  const cola = new ColaAlternativa(new AlmacenEnMemoria(), reloj, { uuid: contadorUuids() })
  for (const tipo of ['entrada', 'salida']) {
    estado.monotono += 60_000
    await cola.capturar(
      { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo },
      CLAVE
    )
  }

  await assert.rejects(
    () =>
      cola.enviar(async () => {
        throw new Error('sin red')
      }),
    /sin red/
  )
  assert.equal(cola.pendientes(), 2, 'un envío fallido no puede perder marcas')
})

test('al volver la red sólo se quitan las incorporadas y las duplicadas', async () => {
  const { reloj, estado } = terminal()
  const cola = new ColaAlternativa(new AlmacenEnMemoria(), reloj, { uuid: contadorUuids() })
  for (const tipo of ['entrada', 'comida_inicio', 'comida_fin']) {
    estado.monotono += 60_000
    await cola.capturar(
      { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo },
      CLAVE
    )
  }

  const respuesta = await cola.enviar(async ({ eventos }) => ({
    incorporadas: [eventos[0].event_uid],
    duplicadas: [eventos[1].event_uid],
    rechazadas: [{ event_uid: eventos[2].event_uid, motivo: 'centro inactivo' }]
  }))

  assert.equal(respuesta.rechazadas.length, 1)
  assert.equal(cola.pendientes(), 1, 'lo rechazado se queda para que alguien lo mire')
  assert.equal(cola.eventos()[0].tipo, 'comida_fin')
})

test('canonico() produce UTC con seis decimales, como el documento del producto', () => {
  assert.equal(canonico(new Date('2026-12-22T18:00:00.123Z')), '2026-12-22T18:00:00.123000Z')
})
