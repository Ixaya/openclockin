<script setup lang="ts">
/**
 * Terminal fija del centro de trabajo: la misma pantalla, sin sesión permanente.
 *
 * La identificación la emite el API, no esta pantalla: aquí no se conoce ningún PIN ni los
 * trabajadores de un centro. Mientras el API no sirva esa ruta, el terminal lo dice y no
 * identifica a nadie — ni siquiera aprovechando una sesión web abierta en el mismo
 * navegador, que no es una identificación del aparato (`modo` sería «web», no «terminal»).
 *
 * **Entrada del demo.** Para que el demo público se pueda recorrer en dos toques, arriba hay una
 * lista corta con las seis personas sintéticas (`EMP-001…EMP-006`). No es una autenticación de
 * producto y no la inventa esta capa: el formulario va a `/t/<centro>/demo/identificar`, que
 * pide al **API** que abra la sesión de la cuenta pública del demo (`docs/DEMO.md`). La cookie
 * `oci_demo_terminal` que queda sólo dice «esta pantalla entró por la lista del demo»; la
 * identidad la sigue dando el API. El día que exista `POST /t/<centro>/identificar` de verdad
 * (`t_b73fab0d`), la lista se borra y el terminal vuelve a ser sólo PIN o tarjeta.
 */
import type { EstadoApi, ProblemaApi } from '~~/server/utils/contrato'
import { diaLargo, horaLocalSeg, huellaCorta } from '~/utils/formato'
import { TRABAJADORES_DEMO } from '~/utils/demo'

const ruta = useRoute()
const centro = computed(() => String(ruta.params.centro ?? ''))
const marcaId = typeof ruta.query.marca === 'string' ? ruta.query.marca : undefined
const duplicada = ruta.query.duplicada === '1'

const { data: resultado } = await useEstadoPhp(
  `terminal:${centro.value}:${marcaId ?? 'hoy'}:${duplicada ? 'd' : 'n'}`,
  { centro: centro.value, marca: marcaId, duplicada }
)

const estado = computed<EstadoApi | null>(() =>
  resultado.value && 'estado' in resultado.value ? resultado.value.estado : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

const MENSAJES: Record<string, string> = {
  csrf: 'El formulario caducó antes de enviarse.',
  pin: 'Ese PIN o esa tarjeta no corresponden a nadie de este centro.',
  vacio: 'Escribe el PIN o pasa la tarjeta.',
  bloqueado: 'Demasiados intentos. Espera unos minutos antes de volver a probar.',
  sesion: 'La identificación caducó.',
  terminal:
    'El servidor de fichaje todavía no sirve la identificación del terminal, así que no se ha identificado a nadie. Esta pantalla no conoce PINs ni personas: la identificación la emite el API.',
  'demo-lista': 'Elige una de las personas de la lista del demo.',
  'demo-acceso':
    'El API no reconoció esa cuenta del demo. Sin sesión no hay a quién apuntar la marca: vuelve a cargar la pantalla.',
  'demo-apagado': 'La entrada rápida de demostración está apagada en esta instalación.'
}
const codigo = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const minutos = typeof ruta.query.min === 'string' ? ruta.query.min : ''
const codigoApi = typeof ruta.query.api === 'string' ? ruta.query.api : ''
const mensaje = codigo
  ? codigo === 'bloqueado' && minutos
    ? `Demasiados intentos fallidos. Vuelve a probar en ${minutos} min.`
    : codigo === 'api'
      ? `El servidor de fichaje contestó ${codigoApi === '0' || codigoApi === '' ? 'sin respuesta' : `HTTP ${codigoApi}`}. No se ha identificado a nadie.`
      : (MENSAJES[codigo] ?? 'No se pudo identificar.')
  : ''

const confirmacion = computed(() => estado.value?.confirmacion ?? null)
const turno = computed(() => estado.value?.turno ?? null)
const principal = computed(() => estado.value?.acciones.principal ?? null)
const secundarias = computed(() => estado.value?.acciones.secundarias ?? [])
const formulario = computed(() => estado.value?.formulario ?? null)

/**
 * La marca de la entrada por la lista del demo. Se puede leer sin JavaScript porque la cookie
 * no es `HttpOnly`: no identifica a nadie (eso lo hace la sesión del API), sólo dice de dónde
 * vino esta pantalla. Si alguien la escribe a mano, sigue sin haber trabajador al que fichar.
 */
const cookieDemo = useCookie<string | null>('oci_demo_terminal')
const porDemo = computed(() => Boolean(cookieDemo.value) && Boolean(estado.value?.trabajador))

/** Identificado *en el terminal*: lo dice el API con `modo`, o se entró por la lista del demo. */
const identificado = computed(
  () =>
    Boolean(estado.value?.trabajador) &&
    (estado.value?.modo === 'terminal' || porDemo.value)
)
const centroConocido = computed(() => Boolean(estado.value?.centro))
const rutaFichaje = computed(() =>
  porDemo.value ? `/t/${centro.value}/demo/fichar` : `/t/${centro.value}/fichar`
)
const rutaSalir = computed(() =>
  porDemo.value ? `/t/${centro.value}/demo/salir` : `/t/${centro.value}/salir`
)

const tituloConfirmacion = computed(() => {
  const etiqueta = confirmacion.value?.marca.etiqueta ?? ''
  return `${etiqueta.charAt(0).toUpperCase()}${etiqueta.slice(1)} registrada`
})

useHead({ title: 'Kiosko · OpenClockIn' })
</script>

<template>
  <main v-if="estado" id="principal" tabindex="-1" class="pantalla pantalla--kiosko">
    <div class="kiosko__barra">
      <!-- El nombre del sistema («Kiosko del centro») lo pone la cabecera del producto en el
           cascarón: aquí no se repite. Esta barra es sólo la salida del aparato. -->
      <!-- Salida discreta: la pone la pantalla, no el aparato; en el centro no se pulsa nunca. -->
      <NuxtLink to="/" class="kiosko__salir" rel="nofollow">Salir del kiosko</NuxtLink>
    </div>

    <div class="terminal">
      <h1 class="terminal__titulo mt-1">{{ estado.centro?.nombre ?? 'Centro de trabajo' }}</h1>

      <p class="nota mt-2">
        Las marcas de este aparato salen con «Sello de pruebas»: no las emite un prestador de
        servicios de certificación acreditado, así que no son una constancia NOM-151.
      </p>

      <p v-if="!centroConocido" class="aviso" role="alert">
        <strong>Atención.</strong> El servidor no reconoce ningún centro con el código
        <code class="mono">{{ centro }}</code
        >. Comprueba el enlace de este terminal.
      </p>

      <p v-if="mensaje" class="aviso" role="alert"><strong>Atención.</strong> {{ mensaje }}</p>

      <!-- 1 · Sin identificación: lista del demo arriba; PIN o tarjeta debajo -->
      <template v-if="!identificado">
        <section class="demo-entrada mt-4" aria-labelledby="titulo-demo">
          <h2 id="titulo-demo" class="demo-entrada__titulo">Entrada rápida de demostración</h2>
          <p class="nota mt-1">
            Toca tu nombre y luego el botón de fichar. Sin PIN: es la lista del demo, no una
            identificación de producto.
          </p>

          <form
            method="post"
            :action="`/t/${centro}/demo/identificar`"
            class="demo-entrada__lista mt-3"
          >
            <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
            <button
              v-for="persona in TRABAJADORES_DEMO"
              :key="persona.codigo"
              type="submit"
              name="trabajador"
              :value="persona.codigo"
              class="boton-trabajador"
            >
              <span class="boton-trabajador__codigo">{{ persona.codigo }}</span>
              <span class="boton-trabajador__nombre">{{ persona.nombre }}</span>
            </button>
          </form>
        </section>

        <details class="terminal-producto mt-6">
          <summary>Terminal de producto: PIN o tarjeta</summary>

          <h2 class="rotulo mt-4">Con la tarjeta del centro</h2>
          <form
            method="post"
            :action="`/t/${centro}/identificar`"
            class="teclado"
            autocomplete="off"
          >
            <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
            <div class="campo">
              <label for="tarjeta">Pasa la tarjeta por el lector</label>
              <input
                id="tarjeta"
                name="tarjeta"
                type="text"
                inputmode="none"
                autocomplete="off"
                autocapitalize="off"
                spellcheck="false"
                aria-describedby="tarjeta-ayuda"
              />
            </div>
            <p id="tarjeta-ayuda" class="nota mt-1">
              El lector escribe el número y pulsa Enter por ti.
            </p>
            <button type="submit" class="boton-secundario boton-secundario--ancho mt-3">
              <span class="boton-secundario__texto">Identificarme con la tarjeta</span>
            </button>
          </form>

          <h2 class="rotulo mt-6">Con tu PIN</h2>
          <form method="post" :action="`/t/${centro}/identificar`" class="teclado">
            <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
            <div class="campo">
              <label for="pin">PIN de 4 dígitos</label>
              <input
                id="pin"
                name="pin"
                type="password"
                inputmode="numeric"
                pattern="[0-9]{4}"
                maxlength="4"
                autocomplete="off"
                required
              />
            </div>
            <button type="submit" class="boton-secundario boton-secundario--ancho mt-3">
              <span class="boton-secundario__texto">Continuar</span>
            </button>
          </form>
        </details>
      </template>

      <!-- 2 · Identificado: confirmación o fichaje -->
      <template v-else>
        <section
          v-if="confirmacion"
          class="confirmacion mt-5"
          aria-labelledby="titulo-confirmacion"
        >
          <p class="rotulo">Marca registrada</p>
          <h2 id="titulo-confirmacion" tabindex="-1" autofocus class="mt-1">
            {{ tituloConfirmacion }}
          </h2>
          <p class="confirmacion__hora">
            <time :datetime="confirmacion.marca.servidorUtc">
              {{ horaLocalSeg(confirmacion.marca.servidorUtc, estado.servidor.zona) }}
            </time>
          </p>
          <p class="confirmacion__contexto">
            Hora del servidor ·
            {{ diaLargo(confirmacion.marca.servidorUtc, estado.servidor.zona) }}
          </p>
          <p class="confirmacion__contexto">
            <strong>{{ estado.trabajador?.nombre }}</strong>
          </p>

          <p v-if="confirmacion.duplicada" class="duplicada">
            Ya estaba registrada: no se creó otra marca.
          </p>

          <SelloEstado
            :sello="confirmacion.marca.sello"
            :zona="estado.servidor.zona"
            :sellado-activo="estado.sellado.activo"
          />

          <p class="confirmacion__huella">
            Huella SHA-256:
            <code class="mono" :title="confirmacion.marca.hash">{{
              huellaCorta(confirmacion.marca.hash)
            }}</code>
            · origen: {{ confirmacion.marca.origen === 'terminal' ? 'terminal del centro' : 'web' }}
          </p>

          <ul class="confirmacion__pasos">
            <!-- En el demo, «siguiente persona» cierra la sesión del API: si no, la lista del
                 demo no vuelve a salir y el aparato se queda con la persona anterior. -->
            <li v-if="porDemo">
              <form method="post" :action="rutaSalir">
                <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
                <button type="submit">Siguiente persona</button>
              </form>
            </li>
            <li v-else><NuxtLink :to="`/t/${centro}`">Siguiente persona</NuxtLink></li>
          </ul>
        </section>

        <template v-else>
          <p v-if="porDemo" class="nota mt-2">
            <strong>Demostración.</strong> Entraste como
            <strong>{{ estado.trabajador?.nombre }}</strong> desde la lista del demo: no es una
            identificación del aparato, que es lo que sirve —o servirá— el API del terminal.
          </p>
          <p v-else class="nota mt-2">
            <strong>{{ estado.trabajador?.nombre }}</strong> · identificado en este terminal
          </p>

          <div class="rejilla">
            <EstadoTurno
              :turno="turno"
              :ultima="estado.ultima"
              :ahora-utc="estado.servidor.ahoraUtc"
              :zona="estado.servidor.zona"
            />

            <section class="tarjeta tarjeta--accion" aria-labelledby="titulo-accion">
              <p class="rotulo">Siguiente marca</p>
              <p id="titulo-accion" class="accion__que">
                Vas a fichar <strong>{{ principal?.que }}</strong>.
              </p>
              <p class="accion__detalle">{{ principal?.detalle }}</p>
              <BotonFichaje
                v-if="principal"
                :accion="principal"
                :formulario="formulario"
                :destino="rutaFichaje"
              />
              <template v-if="secundarias.length > 0">
                <h3 class="rotulo mt-5">Otras marcas</h3>
                <ul class="secundarias">
                  <li v-for="accion in secundarias" :key="accion.tipo">
                    <BotonFichaje :accion="accion" :formulario="formulario" :destino="rutaFichaje" />
                  </li>
                </ul>
              </template>
            </section>
          </div>

          <form method="post" :action="rutaSalir" class="mt-5">
            <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
            <button type="submit" class="boton-secundario boton-secundario--ancho">
              <span class="boton-secundario__texto">No soy yo</span>
              <span class="boton-secundario__sub">Vuelve al teclado sin dejar sesión abierta.</span>
            </button>
          </form>
        </template>
      </template>

      <p class="nota mt-6">
        El enlace de este terminal se puede imprimir como QR:
        <code class="mono">/t/{{ centro }}</code
        >. La cámara del móvil abre esta pantalla.
      </p>
    </div>
  </main>

  <ProblemaApi v-else-if="problema" :problema="problema" />
</template>
