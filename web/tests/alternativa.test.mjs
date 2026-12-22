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
  CLAVE_REFERENCIA,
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
  const almacen = new AlmacenEnMemoria()
  const reloj = new RelojDeReferencia({ pared: Date.now, monotono: () => 0 }, almacen)
  const cola = new ColaAlternativa(almacen, reloj)

  assert.equal(reloj.rehidratar(), false, 'un terminal que nunca sincronizó no tiene nada guardado')
  assert.equal(reloj.fuente, null)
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

test('al sincronizar, la referencia queda escrita en el almacén del terminal', () => {
  const almacen = new AlmacenEnMemoria()
  const reloj = new RelojDeReferencia(
    { pared: () => BASE_MS + 600_000, monotono: () => 5000 },
    almacen
  )
  reloj.sincronizar(SERVIDOR)

  const guardada = JSON.parse(almacen.getItem(CLAVE_REFERENCIA))
  assert.equal(guardada.version, 1)
  assert.equal(guardada.referencia, SERVIDOR, 'se guarda el instante del servidor, no el de pared')
  assert.equal(guardada.pared_ms, BASE_MS + 600_000, 'y la hora de pared de ese mismo momento')
  assert.equal(guardada.monotono_ms, 5000)
  assert.equal(reloj.fuente, 'sincronizacion')
})

test('tras un corte de energía el terminal rehidrata la referencia y sigue fichando', async () => {
  const almacen = new AlmacenEnMemoria()
  const uuid = contadorUuids()

  // Proceso 1: el terminal se sincroniza una vez y captura dos marcas con la red caída.
  let monotono = 1000
  let pared = BASE_MS + 600_000 // el reloj del aparato va 10 min adelantado
  const relojAntes = new RelojDeReferencia({ pared: () => pared, monotono: () => monotono }, almacen)
  relojAntes.sincronizar(SERVIDOR)
  const colaAntes = new ColaAlternativa(almacen, relojAntes, { uuid })
  for (const tipo of ['entrada', 'comida_inicio']) {
    await colaAntes.capturar(
      { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo },
      CLAVE
    )
    monotono += 60_000
    pared += 60_000
  }
  assert.equal(colaAntes.pendientes(), 2)
  assert.equal(relojAntes.fuente, 'sincronizacion')

  // Corte de energía: el contador monótono vuelve a cero y el aparato pasa una hora apagado.
  monotono = 0
  pared += 3_600_000

  // Proceso 2, con el almacén que sobrevive al corte y la red todavía caída.
  const relojDespues = new RelojDeReferencia(
    { pared: () => pared, monotono: () => monotono },
    almacen
  )
  assert.equal(relojDespues.sincronizado, false, 'en RAM no queda nada: hay que rehidratar')
  assert.equal(relojDespues.rehidratar(), true, 'la referencia del almacén se recupera al arrancar')
  assert.equal(relojDespues.sincronizado, true)
  assert.equal(relojDespues.fuente, 'almacen')
  assert.equal(relojDespues.referencia, SERVIDOR, 'la última referencia sincronizada, no una nueva')

  const colaDespues = new ColaAlternativa(almacen, relojDespues, { uuid })
  assert.equal(colaDespues.pendientes(), 2, 'las marcas en cola siguen ahí')

  const evento = await colaDespues.capturar(
    { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo: 'comida_fin' },
    CLAVE
  )

  // 18:00 de referencia + 62 min transcurridos desde la sincronización (2 min de las marcas
  // anteriores + 1 h de aparato apagado), medidos con la hora de pared, que es la única que
  // sobrevive al corte. La hora de pared no se usa como hora de la marca.
  assert.equal(evento.occurred_at, '2026-12-22T19:02:00.000000Z')
  assert.equal(evento.captured_at, '2026-12-22T19:12:00.000000Z', 'el aparato sigue 10 min adelantado')
  assert.equal(evento.clock_reference_at, SERVIDOR)
  assert.equal(
    evento.clock_offset_seconds,
    600,
    'se declara el desvío conocido al sincronizar: no se recalcula ni se inventa'
  )
  assert.match(evento.signature, /^[0-9a-f]{64}$/, 'la marca rehidratada se firma igual que las demás')
  assert.equal(colaDespues.pendientes(), 3)
})

test('una sincronización después del reinicio sustituye la referencia y vuelve al reloj monótono', async () => {
  const almacen = new AlmacenEnMemoria()
  const uuid = contadorUuids()
  let monotono = 1000
  let pared = BASE_MS + 600_000

  const primera = new RelojDeReferencia({ pared: () => pared, monotono: () => monotono }, almacen)
  primera.sincronizar(SERVIDOR)

  // Reinicio y vuelta de la red: se sincroniza otra vez con una hora de servidor más nueva.
  monotono = 0
  pared += 7_200_000
  const segunda = new RelojDeReferencia({ pared: () => pared, monotono: () => monotono }, almacen)
  segunda.rehidratar()
  segunda.sincronizar('2026-12-22T20:00:00.000000Z')
  assert.equal(segunda.fuente, 'sincronizacion')
  assert.equal(JSON.parse(almacen.getItem(CLAVE_REFERENCIA)).referencia, '2026-12-22T20:00:00.000000Z')

  const cola = new ColaAlternativa(almacen, segunda, { uuid })
  const evento = await cola.capturar(
    { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo: 'salida' },
    CLAVE
  )
  assert.equal(evento.occurred_at, '2026-12-22T20:00:00.000000Z')
  assert.equal(evento.clock_offset_seconds, 600)
})

test('una referencia guardada ilegible no se usa: mejor no fichar que inventar la hora', async () => {
  const almacen = new AlmacenEnMemoria()
  almacen.setItem(CLAVE_REFERENCIA, '{"version":1,"referencia":"no-es-una-fecha","pared_ms":0}')
  const reloj = new RelojDeReferencia({ pared: Date.now, monotono: () => 0 }, almacen)
  const cola = new ColaAlternativa(almacen, reloj)

  assert.equal(reloj.rehidratar(), false)
  assert.equal(reloj.fuente, null)
  await assert.rejects(
    () =>
      cola.capturar(
        { terminal_code: 'CDMX-01', worker_code: 'EMP-001', site_code: 'CDMX-01', tipo: 'entrada' },
        CLAVE
      ),
    SinReferenciaDeTiempo
  )

  almacen.setItem(CLAVE_REFERENCIA, 'no es json')
  assert.equal(new RelojDeReferencia({ pared: Date.now, monotono: () => 0 }, almacen).rehidratar(), false)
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
