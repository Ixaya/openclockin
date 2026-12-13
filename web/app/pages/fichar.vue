<script setup lang="ts">
/**
 * Pantalla de fichaje. Todo lo que se pinta aquí está en el HTML que sirve el
 * servidor: con JavaScript apagado se ve igual y el botón envía el formulario.
 */
import type { EstadoApi } from '~~/server/utils/estado'
import { diaLargo, horaLocalSeg, huellaCorta } from '~/utils/formato'

const ruta = useRoute()
const marcaId = typeof ruta.query.marca === 'string' ? ruta.query.marca : undefined
const duplicada = ruta.query.duplicada === '1'

const traer = useRequestFetch()
const { data: estado } = await useAsyncData(
  `fichar:${marcaId ?? 'hoy'}:${duplicada ? 'dup' : 'normal'}`,
  () =>
    traer<EstadoApi>('/api/estado', {
      query: { marca: marcaId, duplicada: duplicada ? '1' : undefined }
    })
)

if (!estado.value?.trabajador) {
  await navigateTo('/entrar?motivo=sesion', { redirectCode: 302 })
}

const MENSAJES: Record<string, string> = {
  csrf: 'El formulario caducó antes de enviarse. Inténtalo otra vez.',
  tipo: 'No se reconoció la marca solicitada.',
  sesion: 'Tu sesión terminó. Vuelve a entrar.'
}
const codigoError = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const mensajeError = codigoError ? (MENSAJES[codigoError] ?? 'No se pudo fichar.') : ''

const confirmacion = computed(() => estado.value?.confirmacion ?? null)
const turno = computed(() => estado.value?.turno ?? null)
const principal = computed(() => estado.value?.acciones.principal ?? null)
const secundarias = computed(() => estado.value?.acciones.secundarias ?? [])
const formulario = computed(() => estado.value?.formulario ?? null)

const tituloConfirmacion = computed(() => {
  const etiqueta = confirmacion.value?.marca.etiqueta ?? ''
  return `${etiqueta.charAt(0).toUpperCase()}${etiqueta.slice(1)} registrada`
})

useHead({
  title: confirmacion.value ? `${tituloConfirmacion.value} · OpenClockIn` : 'Fichar · OpenClockIn'
})
</script>

<template>
  <main v-if="estado && estado.trabajador" id="principal" tabindex="-1" class="pantalla">
    <!-- ---------- Confirmación: la marca ya está hecha ---------- -->
    <section v-if="confirmacion" class="confirmacion" aria-labelledby="titulo-confirmacion">
      <p class="rotulo">Marca registrada</p>
      <h1 id="titulo-confirmacion" tabindex="-1" autofocus>{{ tituloConfirmacion }}</h1>

      <p class="confirmacion__hora">
        <time :datetime="confirmacion.marca.servidorUtc">
          {{ horaLocalSeg(confirmacion.marca.servidorUtc, estado.servidor.zona) }}
        </time>
      </p>
      <p class="confirmacion__contexto">
        Hora del servidor · {{ estado.centro?.nombre }} ·
        {{ diaLargo(confirmacion.marca.servidorUtc, estado.servidor.zona) }} ·
        {{ estado.servidor.zona }}
      </p>

      <p v-if="confirmacion.duplicada" class="duplicada">
        Esta marca ya estaba registrada hace un momento: no se creó otra. La hora que ves es la de
        la primera.
      </p>

      <SelloEstado :sello="confirmacion.marca.sello" :zona="estado.servidor.zona" />

      <p class="confirmacion__huella">
        Huella SHA-256 del registro:
        <code class="mono" :title="confirmacion.marca.hash">{{
          huellaCorta(confirmacion.marca.hash)
        }}</code>
        · origen: {{ confirmacion.marca.origen === 'terminal' ? 'terminal del centro' : 'web' }}
      </p>

      <ul class="confirmacion__pasos">
        <li><NuxtLink to="/fichar">Volver a fichar</NuxtLink></li>
        <li><NuxtLink to="/mis-marcas">Ver mis marcas</NuxtLink></li>
        <li v-if="estado.modo === 'web'">
          <form method="post" action="/salir">
            <input type="hidden" name="_csrf" :value="estado.formulario?.csrf ?? ''" />
            <button type="submit">Cerrar sesión</button>
          </form>
        </li>
      </ul>

      <p class="nota mt-5">
        Sin PSC contratado no hay constancia válida: esta instalación entrega el mecanismo, el
        cumplimiento es de cada centro de trabajo con su propio prestador.
      </p>
    </section>

    <!-- ---------- Fichaje ---------- -->
    <template v-else>
      <header>
        <h1>Fichar</h1>
        <p class="nota mt-2">
          {{ estado.trabajador.nombre }} · {{ estado.centro?.nombre }} ·
          {{ diaLargo(estado.servidor.ahoraUtc, estado.servidor.zona) }}
        </p>
      </header>

      <p v-if="mensajeError" class="aviso" role="alert">
        <strong>No se fichó.</strong> {{ mensajeError }}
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

      <p class="nota mt-6">
        La hora que se guarda es la del servidor, no la del teléfono.
        <NuxtLink to="/mis-marcas">Ver mis marcas del periodo</NuxtLink>.
      </p>
    </template>
  </main>
</template>
