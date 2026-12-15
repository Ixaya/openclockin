/**
 * Vector fijo del documento canónico del fichaje.
 *
 * La forma canónica **no la define la interfaz**: la define el ledger aprobado
 * (`feat/punch-ledger`, commit a68f39e) en `src/PunchCanonicalizer.php` y
 * `docs/EVIDENCE.md` §3. Esta prueba existe para que se note el día que
 * `registroCanonico()` se separe de ese documento: los valores y el hex esperado
 * están escritos a mano aquí, no calculados a partir del propio adaptador.
 *
 * Vectores:
 *  1. `fixtures/local-tsa/expected.json` del ledger (`record_hash` del punch de
 *     `docs/EVIDENCE.md` §3). Ese hex **lo produjo el ledger**, no nosotros.
 *  2. `tests/CanonicalizationTest.php` del ledger: el literal que su propia suite
 *     afirma (`testTheCanonicalFormIsPinnedByAHandWrittenVector`); el hex de abajo
 *     es el SHA-256 de ese literal.
 *
 * Se ejecuta con el resto: `npm run build && npm test`.
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { createHash } from 'node:crypto'
import {
  CANON,
  KIND,
  hashDe,
  instanteCanonico,
  jsonCanonico,
  registroCanonico
} from '../server/utils/dominio.ts'
import { TIPOS } from '../server/utils/contrato.ts'

const sha256 = (texto) => createHash('sha256').update(texto, 'utf8').digest('hex')

/* --------------------------------------------------------- vector 1 (ledger) */

// Punch de fixtures/local-tsa/expected.json y de docs/EVIDENCE.md §3 del ledger.
const LEDGER = {
  uid: '3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f',
  workerCode: 'EMP-001',
  siteCode: 'MTY-01',
  shiftDate: '2026-12-13',
  kind: 'in',
  occurredAt: '2026-12-13T14:03:07.123456Z',
  origin: 'web'
}

// Literal copiado de docs/EVIDENCE.md §3.
const LEDGER_CANONICO =
  '{"canon":"openclockin/punch/v1","kind":"in","occurred_at":"2026-12-13T14:03:07.123456Z",' +
  '"origin":"web","punch_uid":"3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f","shift_date":"2026-12-13",' +
  '"site_code":"MTY-01","supersedes":null,"worker_code":"EMP-001"}'

// El `record_hash` que el ledger guardó para ese punch.
const LEDGER_HASH = '749d740f0c64242eb52f097d264e138327f161fdbead152a6e68c1a4929085bd'

test('el punch de EVIDENCE §3 del ledger da su record_hash', () => {
  const canonico = registroCanonico({
    kind: LEDGER.kind,
    occurredAt: LEDGER.occurredAt,
    origin: LEDGER.origin,
    punchUid: LEDGER.uid,
    shiftDate: LEDGER.shiftDate,
    siteCode: LEDGER.siteCode,
    supersedes: null,
    workerCode: LEDGER.workerCode
  })

  assert.equal(canonico, LEDGER_CANONICO, 'el documento canónico no es el del ledger')
  assert.equal(hashDe(canonico), LEDGER_HASH, 'el SHA-256 no es el record_hash del ledger')
  console.log(`    vector del ledger    ${LEDGER_HASH}`)
})

/* ------------------------------------- vector 2 (CanonicalizationTest.php) */

// `testTheCanonicalFormIsPinnedByAHandWrittenVector` de tests/CanonicalizationTest.php.
const TEST_CANONICO =
  '{"canon":"openclockin/punch/v1","kind":"out","occurred_at":"2026-12-31T23:59:59.000001Z",' +
  '"origin":"terminal","punch_uid":"0d9f3c1b-2a3e-4b5c-8d6e-7f8091a2b3c4","shift_date":"2026-12-31",' +
  '"site_code":"GDL-02","supersedes":null,"worker_code":"EMP-777"}'

const TEST_HASH = '87d57104948629d3f75dc945e233cc4536b742d256e9de514eee8bc4e7ffdb9a'

test('el vector escrito a mano en CanonicalizationTest.php se reproduce', () => {
  const canonico = registroCanonico({
    kind: 'out',
    occurredAt: '2026-12-31T23:59:59.000001Z',
    origin: 'terminal',
    punchUid: '0d9f3c1b-2a3e-4b5c-8d6e-7f8091a2b3c4',
    shiftDate: '2026-12-31',
    siteCode: 'GDL-02',
    supersedes: null,
    workerCode: 'EMP-777'
  })

  assert.equal(canonico, TEST_CANONICO)
  assert.equal(hashDe(canonico), TEST_HASH)
  console.log(`    vector de la suite    ${TEST_HASH}`)
})

/* ------------------------------------------------------------- las reglas */

test('el documento lleva los nueve campos del ledger y ningún dato de la base', () => {
  const canonico = registroCanonico({
    kind: 'in',
    occurredAt: '2026-12-13T14:03:07.123456Z',
    origin: 'web',
    punchUid: LEDGER.uid,
    shiftDate: '2026-12-13',
    siteCode: 'MTY-01',
    supersedes: null,
    workerCode: 'EMP-001'
  })

  assert.deepEqual(
    Object.keys(JSON.parse(canonico)),
    ['canon', 'kind', 'occurred_at', 'origin', 'punch_uid', 'shift_date', 'site_code', 'supersedes', 'worker_code'],
    'faltan o sobran campos: la lista es la de src/PunchCanonicalizer.php'
  )
  for (const prohibido of ['id', 'worker_id', 'site_id', 'shift_id', 'created_at', 'now']) {
    assert.ok(!canonico.includes(`"${prohibido}"`), `el documento lleva un dato de la base: ${prohibido}`)
  }
  assert.equal(JSON.parse(canonico).canon, CANON, 'canon no es la versión v1')
  assert.equal(CANON, 'openclockin/punch/v1')
})

test('el orden de las claves no cambia los bytes', () => {
  const ordenado = jsonCanonico({ canon: 'x', kind: 'in', worker_code: 'EMP-001' })
  const desordenado = { worker_code: 'EMP-001', kind: 'in', canon: 'x' }

  assert.equal(jsonCanonico(desordenado), ordenado)
  assert.equal(ordenado, '{"canon":"x","kind":"in","worker_code":"EMP-001"}')
})

test('los seis tipos de la interfaz son los seis kind del ledger', () => {
  assert.deepEqual(Object.keys(KIND), [...TIPOS])
  assert.deepEqual(Object.values(KIND), [
    'in',
    'out',
    'meal_start',
    'meal_end',
    'break_start',
    'break_end'
  ])
})

test('el instante va en UTC con seis decimales', () => {
  assert.equal(instanteCanonico(new Date('2026-12-13T14:03:07.123Z')), '2026-12-13T14:03:07.123000Z')
  assert.equal(instanteCanonico(new Date('2026-12-13T08:03:07.000Z')), '2026-12-13T08:03:07.000000Z')
  assert.equal(instanteCanonico('2026-12-13T14:03:07.123456Z'), '2026-12-13T14:03:07.123000Z')
  assert.throws(() => instanteCanonico('ayer'), TypeError)
})

test('todo lo no ASCII va escapado, como en CanonicalJson', () => {
  const canonico = jsonCanonico({ reason: 'Marcó con el reloj del compañero: se corrige' })

  assert.equal(canonico, '{"reason":"Marc\\u00f3 con el reloj del compa\\u00f1ero: se corrige"}')
  assert.ok(!canonico.includes('ñ'), 'quedó un carácter sin escapar')
})

test('un float se rechaza en vez de formatearse', () => {
  assert.throws(() => jsonCanonico({ accuracy: 0.1 }), TypeError)
})

test('el mismo documento en dos ejecuciones da el mismo hash', () => {
  const documento = {
    kind: LEDGER.kind,
    occurredAt: LEDGER.occurredAt,
    origin: LEDGER.origin,
    punchUid: LEDGER.uid,
    shiftDate: LEDGER.shiftDate,
    siteCode: LEDGER.siteCode,
    supersedes: null,
    workerCode: LEDGER.workerCode
  }

  assert.equal(sha256(registroCanonico(documento)), sha256(registroCanonico(documento)))
  assert.equal(sha256(LEDGER_CANONICO), LEDGER_HASH)
})
