/**
 * AGPL-3.0 §13: quien usa este programa por red tiene que poder pedir el código que corre.
 *
 * Se mide sobre el **HTML servido**, no sobre la plantilla: el defecto que esta suite cierra no
 * estaba en el marcado —`<a :href="sourceUrl">` estaba bien escrito— sino en que
 * `web/nuxt.config.ts` no declaraba `runtimeConfig.public.sourceUrl`, así que el valor llegaba
 * `undefined` y Vue servía `<a rel="noopener noreferrer">`, un texto que *parece* un enlace y no
 * lleva a ningún sitio. Una captura no lo distingue; `getAttribute('href')` sí.
 *
 * No hace falta PostgreSQL ni PHP: la cáscara (pie y portada) se renderiza aunque el API no
 * conteste, y es ahí donde vive el enlace. Por eso usa `levantarInterfaz()`, no `levantar()`.
 *
 * El valor esperado no es una constante de esta prueba: es el que declara **el entorno en el que
 * se corre**. `levantarInterfaz()` hereda `process.env`, así que si quien instala el demo definió
 * `NUXT_PUBLIC_SOURCE_URL=https://mi-copia…`, lo correcto —y lo que la AGPL §13 le pide— es que su
 * despliegue sirva *esa* URL. Comparar contra el repositorio de origen convertiría un despliegue
 * bien configurado en un rojo de la suite.
 *
 * Requisito: `npm run build` en `web/`.
 */
import { after, before, test } from 'node:test'
import assert from 'node:assert/strict'
import { levantarInterfaz } from './support/entorno.mjs'

/** El repositorio público de origen: el valor por defecto declarado en `nuxt.config.ts`. */
const ORIGEN = 'https://github.com/Ixaya/openclockin'

/**
 * Lo que esta instalación tiene que servir: la variable que documenta el despliegue si está
 * definida (Nuxt la aplica sobre `runtimeConfig.public.sourceUrl` sin recompilar), y el origen
 * declarado si no. Se lee una sola vez, al arrancar la suite: es la referencia contra la que se
 * miden los cuatro `href`, y no cambia a mitad de la corrida.
 */
const ESPERADO = process.env.NUXT_PUBLIC_SOURCE_URL ?? ORIGEN

/** Las pantallas que llevan el pie (el kiosko no lo lleva: es un aparato, no una página). */
const RUTAS = ['/', '/fichar', '/entrar', '/admin']

/** Todos los enlaces al código fuente del HTML, con su `href` tal cual se sirvió. */
function enlacesAlCodigo(html) {
  const salida = []
  for (const coincidencia of html.matchAll(/<a\s([^>]*)>([^<]*Código fuente de esta versión[^<]*)<\/a>/g)) {
    const href = coincidencia[1].match(/href="([^"]*)"/)
    salida.push({ href: href ? href[1] : null, texto: coincidencia[2].trim() })
  }
  return salida
}

let interfaz

before(async () => {
  interfaz = await levantarInterfaz()
})

after(() => {
  interfaz?.cerrar()
})

test('el enlace al código fuente se sirve con href, en las cuatro pantallas con pie', async () => {
  for (const ruta of RUTAS) {
    const respuesta = await fetch(`${interfaz.base}${ruta}`)
    const html = await respuesta.text()
    const enlaces = enlacesAlCodigo(html)

    assert.ok(enlaces.length > 0, `${ruta}: no hay enlace al código fuente en el HTML servido`)
    for (const enlace of enlaces) {
      assert.equal(enlace.texto, 'Código fuente de esta versión', `${ruta}: cambió el texto del enlace`)
      assert.ok(enlace.href, `${ruta}: el enlace se sirve sin href (no es un enlace)`)
      assert.equal(
        enlace.href,
        ESPERADO,
        `${ruta}: el href servido no es el que declara esta instalación (${ESPERADO})`
      )
    }
  }
})

test('la portada lleva el enlace en el pie y en la nota de licencia', async () => {
  const html = await (await fetch(`${interfaz.base}/`)).text()
  assert.equal(enlacesAlCodigo(html).length, 2, 'la portada tiene que servirlo dos veces (pie y licencia)')
})

test('quien instala reapunta la URL por entorno, sin recompilar', async () => {
  const copia = 'https://example.org/openclockin-de-mi-organizacion'
  const puertoCopia = Number(new URL(interfaz.base).port) + 41
  const otra = await levantarInterfaz({ puerto: puertoCopia, entorno: { NUXT_PUBLIC_SOURCE_URL: copia } })

  try {
    const html = await (await fetch(`${otra.base}/entrar`)).text()
    const enlaces = enlacesAlCodigo(html)
    assert.equal(enlaces.length, 1, 'la pantalla de entrada tiene que servir el enlace una vez')
    assert.equal(enlaces[0].href, copia, 'NUXT_PUBLIC_SOURCE_URL no reapuntó el enlace')
  } finally {
    otra.cerrar()
  }
})
