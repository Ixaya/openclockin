/**
 * El aviso «sin JavaScript» de las cifras no puede llevar elementos dentro.
 *
 * Con JavaScript encendido el analizador HTML no crea los nodos que van dentro de `<noscript>`:
 * deja su contenido como un único nodo de texto con el marcado literal. El vnode que arma el
 * cliente espera un elemento dentro, y Vue avisa al hidratar («Hydration completed but contains
 * mismatches»). Medido en `/fichar` con turno abierto (`ComoVas`) y en el kiosko `/t/<centro>`
 * con turno abierto (`EstadoTurno`).
 *
 * La prueba mira el árbol de la plantilla que compila cada componente —de ahí sale exactamente el
 * HTML que sirve Nuxt— y exige que el `<noscript>` sólo contenga texto, con el aviso intacto y una
 * sola vez. No necesita PHP ni PostgreSQL, así que corre en cualquier sitio:
 *
 *   node --test tests/
 */
import { test } from 'node:test'
import assert from 'node:assert/strict'
import { readdirSync, readFileSync } from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { parse } from 'vue/compiler-sfc'

const AQUI = path.dirname(fileURLToPath(import.meta.url))
const APP = path.join(AQUI, '..', 'app')
const AVISO =
  'Sin JavaScript la cifra es la de la carga de la página; recarga para verla al día.'

/** Los tipos de nodo de la plantilla que hacen falta aquí. */
const ELEMENTO = 1
const TEXTO = 2
const ATRIBUTO = 6

/** Todos los `.vue` de `app/`, en orden, para no depender del sistema de ficheros. */
function componentes(dir) {
  const encontrados = []
  for (const entrada of readdirSync(dir, { withFileTypes: true })) {
    const ruta = path.join(dir, entrada.name)
    if (entrada.isDirectory()) encontrados.push(...componentes(ruta))
    else if (entrada.name.endsWith('.vue')) encontrados.push(ruta)
  }
  return encontrados.sort()
}

/** Los `<noscript>` de una plantilla, mire donde mire (dentro de `v-if`, de `v-for`, de un slot). */
function noscripts(nodo, encontrados = []) {
  if (nodo.type === ELEMENTO && nodo.tag === 'noscript') encontrados.push(nodo)
  for (const hijo of nodo.children ?? []) noscripts(hijo, encontrados)
  for (const rama of nodo.branches ?? []) noscripts(rama, encontrados)
  return encontrados
}

/** Las clases estáticas de un elemento de la plantilla. */
function clases(nodo) {
  return nodo.props
    .filter((prop) => prop.type === ATRIBUTO && prop.name === 'class')
    .map((prop) => (prop.value?.content ?? '').trim())
}

function plantillaDe(fichero) {
  const { descriptor, errors } = parse(readFileSync(fichero, 'utf8'), { filename: fichero })
  assert.equal(errors.length, 0, `la plantilla de ${fichero} no se puede leer: ${errors[0]?.message}`)
  assert.ok(descriptor.template?.ast, `${fichero} no tiene plantilla`)
  return descriptor.template.ast
}

test('ningún `<noscript>` de la interfaz lleva un elemento dentro', () => {
  const faltas = []
  for (const fichero of componentes(APP)) {
    for (const nodo of noscripts(plantillaDe(fichero))) {
      const elementos = (nodo.children ?? []).filter((hijo) => hijo.type === ELEMENTO)
      if (elementos.length > 0) {
        faltas.push(
          `${path.relative(APP, fichero)}: <noscript> con ` +
            elementos.map((hijo) => `<${hijo.tag}>`).join(', ') +
            ' dentro'
        )
      }
    }
  }
  assert.deepEqual(
    faltas,
    [],
    'con JavaScript el analizador deja el contenido de <noscript> como texto crudo, y un elemento ' +
      'dentro del <noscript> desajusta la hidratación (Hydration completed but contains ' +
      'mismatches). Deja el aviso como texto suelto dentro del <noscript>:\n  ' +
      faltas.join('\n  ')
  )
})

for (const componente of ['components/ComoVas.vue', 'components/EstadoTurno.vue']) {
  test(`${componente}: el aviso sin JavaScript sigue saliendo, una vez y con su texto`, () => {
    const fichero = path.join(APP, componente)
    const fuente = readFileSync(fichero, 'utf8')
    const encontrados = noscripts(plantillaDe(fichero))

    assert.equal(
      encontrados.length,
      1,
      `${componente} tiene que decir una sola vez que sin JavaScript la cifra es la de la carga`
    )

    const [aviso] = encontrados
    const texto = (aviso.children ?? [])
      .filter((hijo) => hijo.type === TEXTO)
      .map((hijo) => hijo.content)
      .join('')
      .trim()
    assert.equal(texto, AVISO, 'el aviso cambió de texto: es la promesa de la pantalla')
    assert.equal(
      fuente.split(AVISO).length - 1,
      1,
      `${componente} repite el aviso fuera del <noscript>`
    )

    assert.deepEqual(
      clases(aviso),
      ['nota'],
      'el <noscript> lleva la clase de la nota: es lo que le da su tamaño y su color'
    )
  })
}
