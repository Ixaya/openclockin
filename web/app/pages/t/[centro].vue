<script setup lang="ts">
/**
 * Terminal fija del centro de trabajo: la misma pantalla, sin sesión permanente.
 *
 * La identificación la emite el API, no esta pantalla: aquí no se conoce ningún PIN ni los
 * trabajadores de un centro. Mientras el API no sirva esa ruta, el terminal lo dice y no
 * identifica a nadie — ni siquiera aprovechando una sesión web abierta en el mismo
 * navegador, que no es una identificación del aparato (`modo` sería «web», no «terminal»).
 */
import type { EstadoApi, ProblemaApi } from '~~/server/utils/contrato'
import { diaLargo, horaLocalSeg, huellaCorta } from '~/utils/formato'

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
    'El servidor de fichaje todavía no sirve la identificación del terminal, así que no se ha identificado a nadie. Esta pantalla no conoce PINs ni personas: la identificación la emite el API.'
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
/** Identificado *en el terminal*: lo dice el API con `modo`, no una sesión web abierta. */
const identificado = computed(() => estado.value?.modo === 'terminal' && Boolean(estado.value?.trabajador))
const centroConocido = computed(() => Boolean(estado.value?.centro))

const tituloConfirmacion = computed(() => {
  const etiqueta = confirmacion.value?.marca.etiqueta ?? ''
  return `${etiqueta.charAt(0).toUpperCase()}${etiqueta.slice(1)} registrada`
})

useHead({ title: 'Terminal · OpenClockIn' })
</script>

<template>
  <main v-if="estado" id="principal" tabindex="-1" class="pantalla">
    <div class="terminal">
      <p class="rotulo">Terminal del centro</p>
      <h1 class="terminal__titulo mt-1">{{ estado.centro?.nombre ?? 'Centro de trabajo' }}</h1>

      <p v-if="!centroConocido" class="aviso" role="alert">
        <strong>Atención.</strong> El servidor no reconoce ningún centro con el código
        <code class="mono">{{ centro }}</code
        >. Comprueba el enlace de este terminal.
      </p>

      <p v-if="mensaje" class="aviso" role="alert"><strong>Atención.</strong> {{ mensaje }}</p>

      <!-- 1 · Sin identificación: PIN o tarjeta -->
      <template v-if="!identificado">
        <p class="nota mt-2">
          Identifícate para fichar. No queda sesión abierta: la identificación caduca sola y el
          terminal vuelve a pedir el PIN.
        </p>

        <h2 class="rotulo mt-6">Con la tarjeta del centro</h2>
        <form method="post" :action="`/t/${centro}/identificar`" class="teclado" autocomplete="off">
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
      </template>

      <!-- 2 · Identificado: confirmación o fichaje -->
      <template v-else>
        <section v-if="confirmacion" class="confirmacion mt-5" aria-labelledby="titulo-confirmacion">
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

          <SelloEstado :sello="confirmacion.marca.sello" :zona="estado.servidor.zona" />

          <p class="confirmacion__huella">
            Huella SHA-256:
            <code class="mono" :title="confirmacion.marca.hash">{{
              huellaCorta(confirmacion.marca.hash)
            }}</code>
            · origen: {{ confirmacion.marca.origen === 'terminal' ? 'terminal del centro' : 'web' }}
          </p>

          <ul class="confirmacion__pasos">
            <li><NuxtLink :to="`/t/${centro}`">Siguiente persona</NuxtLink></li>
          </ul>
        </section>

        <template v-else>
          <p class="nota mt-2">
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
              <BotonFichaje v-if="principal" :accion="principal" :formulario="formulario" />
              <template v-if="secundarias.length > 0">
                <h3 class="rotulo mt-5">Otras marcas</h3>
                <ul class="secundarias">
                  <li v-for="accion in secundarias" :key="accion.tipo">
                    <BotonFichaje :accion="accion" :formulario="formulario" />
                  </li>
                </ul>
              </template>
            </section>
          </div>

          <form method="post" :action="`/t/${centro}/salir`" class="mt-5">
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
