<script setup lang="ts">
/**
 * Pantalla de fichaje. Todo lo que se pinta aquí está en el HTML que sirve el servidor: con
 * JavaScript apagado se ve igual y el botón envía el formulario.
 *
 * La pantalla no decide nada: la hora, el turno abierto, la marca que toca y el estado del
 * sello vienen del API. Aquí sólo se pinta y se reenvía el formulario.
 */
import type { EstadoApi, ProblemaApi } from '~~/server/utils/contrato'
import { diaLargo, horaLocalSeg, huellaCorta } from '~/utils/formato'

const ruta = useRoute()
const marcaId = typeof ruta.query.marca === 'string' ? ruta.query.marca : undefined
const duplicada = ruta.query.duplicada === '1'

const { data: resultado } = await useEstadoPhp(
  `fichar:${marcaId ?? 'hoy'}:${duplicada ? 'dup' : 'normal'}`,
  { marca: marcaId, duplicada }
)

const estado = computed<EstadoApi | null>(() =>
  resultado.value && 'estado' in resultado.value ? resultado.value.estado : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

// Dos cosas distintas que la pantalla confundía: **no hay sesión** (a entrar) y **hay sesión
// de una cuenta que no ficha** —la de administración—, que merece su propio aviso y no un
// «tu sesión terminó» con la sesión viva. `cuenta` ausente es un API de una versión anterior:
// se mantiene el comportamiento de siempre.
const cuenta = computed(() => estado.value?.cuenta ?? null)
const cuentaConocida = computed(() => estado.value !== null && estado.value.cuenta !== undefined)
const sinPersona = computed(
  () => cuentaConocida.value && cuenta.value !== null && !estado.value?.trabajador
)

if (estado.value && !estado.value.trabajador && !sinPersona.value) {
  await navigateTo('/entrar?motivo=sesion', { redirectCode: 302 })
}

const MENSAJES: Record<string, string> = {
  csrf: 'El formulario caducó antes de enviarse. Inténtalo otra vez.',
  tipo: 'No se reconoció la marca solicitada.',
  idem: 'El formulario llegó con un identificador que no vale. Vuelve a cargar la pantalla.',
  centro: 'El centro de trabajo no está claro: el servidor no sabe dónde apuntar la marca.',
  sinpersona: 'Tu cuenta no está enlazada a ninguna persona: no hay a quién apuntar la marca.',
  inactiva: 'Tu cuenta o tu centro están dados de baja. Habla con quien administre el centro.',
  sesion: 'Tu sesión terminó. Vuelve a entrar.'
}
const codigoError = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const codigoApi = typeof ruta.query.api === 'string' ? ruta.query.api : ''
const mensajeError = codigoError
  ? codigoError === 'api'
    ? `El servidor de fichaje contestó ${codigoApi === '0' || codigoApi === '' ? 'sin respuesta' : `HTTP ${codigoApi}`}. La marca no se ha registrado.`
    : (MENSAJES[codigoError] ?? 'No se pudo fichar.')
  : ''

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
        Id del recibo: <code class="mono" :title="confirmacion.marca.id">{{ confirmacion.marca.id }}</code>
      </p>

      <p class="confirmacion__huella">
        Huella SHA-256 del registro:
        <code class="mono" :title="confirmacion.marca.hash">{{
          huellaCorta(confirmacion.marca.hash)
        }}</code>
        · origen: {{ confirmacion.marca.origen === 'terminal' ? 'terminal del centro' : 'web' }}
      </p>

      <ul class="confirmacion__pasos">
        <li><NuxtLink to="/fichar">Volver a fichar</NuxtLink></li>
        <li><NuxtLink to="/mis-marcas">Ver mi historial</NuxtLink></li>
        <li v-if="estado.modo === 'web'">
          <form method="post" action="/salir">
            <input type="hidden" name="_csrf" :value="estado.formulario?.csrf ?? ''" />
            <button type="submit">Cerrar sesión</button>
          </form>
        </li>
      </ul>

      <p class="nota mt-5">
        Sin un PSC contratado no se emite constancia de tiempo. OpenClockIn entrega el mecanismo:
        pide el sello a tu PSC y lo verifica. El contrato con el PSC es de cada centro de trabajo.
      </p>
    </section>

    <!-- ---------- Fichaje ---------- -->
    <template v-else>
      <header class="fichar__cabecera">
        <div class="fichar__titulo">
          <h1>Fichar</h1>
          <!--
            El historial no es la pantalla de llegada: se entra a trabajar y lo que se ve es
            «cómo vas». Está detrás de este enlace, discreto y siempre a la vista.
          -->
          <p class="fichar__historial">
            <NuxtLink to="/mis-marcas">Ver mi historial</NuxtLink>
          </p>
        </div>
        <p class="nota mt-2">
          {{ estado.trabajador.nombre }} · {{ estado.centro?.nombre }} ·
          {{ diaLargo(estado.servidor.ahoraUtc, estado.servidor.zona) }}
        </p>
      </header>

      <p v-if="mensajeError" class="aviso" role="alert">
        <strong>No se fichó.</strong> {{ mensajeError }}
      </p>

      <div class="rejilla rejilla--fichaje">
        <ComoVas
          :turno="turno"
          :ultima="estado.ultima"
          :ahora-utc="estado.servidor.ahoraUtc"
          :zona="estado.servidor.zona"
          :dia="estado.servidor.dia"
          :periodo="estado.periodo"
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
        La hora que se guarda es la del servidor, no la del teléfono. Se cuenta desde la entrada;
        la comida y las pausas no suman, y el acumulado de hoy es la suma de los tramos del día,
        sin clasificarlos.
      </p>
    </template>
  </main>

  <main v-else-if="estado && sinPersona" id="principal" tabindex="-1" class="pantalla">
    <section class="tarjeta">
      <h1>Esta cuenta no ficha</h1>
      <p class="nota">
        <strong>{{ cuenta?.codigo }}</strong> es una cuenta de administración: no está enlazada a
        una persona, así que no hay marcas que apuntarle. La sesión sigue abierta.
      </p>
      <ul class="confirmacion__pasos">
        <li><a href="/marcas">Consultar las marcas de un trabajador</a></li>
        <li><a href="/panel">Volver al panel</a></li>
        <li>
          <form method="post" action="/salir">
            <input type="hidden" name="_csrf" :value="estado.formulario?.csrf ?? ''" />
            <button type="submit">Cerrar sesión</button>
          </form>
        </li>
      </ul>
    </section>
  </main>

  <ProblemaApi v-else-if="problema" :problema="problema" />
</template>
