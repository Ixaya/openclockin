<script setup lang="ts">
/**
 * Los turnos del día: por trabajador, la entrada y la salida (o «en curso») y las marcas con
 * el estado de su sello, tal como lo emite el API.
 *
 * Ni una cifra de tiempo se calcula aquí: el API dice qué marcas hay, a qué hora y si llevan
 * sello. «En curso» es lo que él contesta en `enCurso`, no una conclusión de la pantalla.
 *
 * La pantalla se pinta en el servidor: sin JavaScript se lee y se navega igual.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'
import type { PortalApi, ResultadoPortal, TrabajadorPortal } from '~~/server/utils/portal'
import { diaLargo } from '~/utils/formato'
import { selloMostrado, TEXTO_SELLO_DE_PRUEBAS } from '~/utils/sello'

const { data: resultado } = await useAsyncData<ResultadoPortal>('admin-portal-turnos', () =>
  // La cookie de quien mira viaja al API: aquí no hay ninguna cuenta de servicio.
  useRequestFetch()<ResultadoPortal>('/api/admin/portal', { ignoreResponseError: true })
)

const portal = computed<PortalApi | null>(() =>
  resultado.value && 'portal' in resultado.value ? resultado.value.portal : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

const zona = computed(() => portal.value?.servidor.zona ?? 'America/Mexico_City')
const dia = computed(() => (portal.value ? diaLargo(portal.value.servidor.ahoraUtc, zona.value) : ''))
const selladoActivo = computed(() => portal.value?.sellado.activo ?? false)

/** Primero quien tiene el turno abierto: es lo que se mira en un panel a las nueve. */
const conTurno = computed<TrabajadorPortal[]>(() =>
  (portal.value?.trabajadores ?? [])
    .filter((trabajador) => trabajador.marcas.length > 0)
    .slice()
    .sort((uno, otro) => Number(otro.enCurso) - Number(uno.enCurso))
)

/** Quien no ha fichado hoy se dice, y no se rellena con una jornada que no existe. */
const sinMarcas = computed<TrabajadorPortal[]>(() =>
  (portal.value?.trabajadores ?? []).filter((trabajador) => trabajador.marcas.length === 0)
)

/** El nombre del sello en cada marca: «Sellada» sólo si lo selló un PSC de verdad. */
function textoSello(marca: TrabajadorPortal['marcas'][number]): string {
  const como = selloMostrado(marca.sello, selladoActivo.value)
  if (como === 'sellada') return 'Sellada'
  return como === 'pruebas' ? 'Sello de pruebas' : 'En cola de sellado'
}

// Sin petición de `/admin` no hay middleware que corte: el `401` del API se traduce aquí al
// mismo destino que la carga dura.
const { aEntrar, sinSesionALaPuerta } = usePuertaPanel()
await sinSesionALaPuerta(problema.value)

useHead({ title: 'Turnos del día · OpenClockIn' })
</script>

<template>
  <main v-if="portal" id="principal" tabindex="-1" class="pantalla">
    <div class="portal">
      <p class="rotulo">Panel administrativo · demo</p>
      <h1 class="mt-1">Turnos del día</h1>
      <p class="nota mt-2">
        {{ dia }}<template v-if="portal.centro"> · {{ portal.centro.nombre }}</template> · datos
        sintéticos de demostración
      </p>

      <NavegacionAdmin actual="turnos" />

      <p v-if="!selladoActivo" class="nota mt-4">{{ TEXTO_SELLO_DE_PRUEBAS }}</p>

      <p v-if="conTurno.length === 0" class="aviso mt-5">
        Hoy no hay ninguna marca todavía. Cuando alguien fiche, su turno aparecerá aquí con la hora
        del servidor y el estado de su sello.
      </p>

      <div v-else class="turnos-admin">
        <section
          v-for="trabajador in conTurno"
          :key="trabajador.codigo"
          class="tarjeta turno-admin"
          :aria-labelledby="`turno-${trabajador.codigo}`"
        >
          <div class="turno__cabecera">
            <h2 :id="`turno-${trabajador.codigo}`" class="turno-admin__nombre">
              {{ trabajador.nombre }}
              <span class="fila-admin__codigo mono">{{ trabajador.codigo }}</span>
            </h2>
            <p>
              <span
                class="etiqueta-estado"
                :class="
                  trabajador.enCurso ? 'etiqueta-estado--corriendo' : 'etiqueta-estado--fuera'
                "
              >
                {{ trabajador.enCurso ? 'En curso' : 'Turno cerrado' }}
              </span>
            </p>
          </div>

          <p class="turno-admin__horas">
            <span>
              Entrada
              <strong class="mono">{{ trabajador.entrada ?? 'sin entrada' }}</strong>
            </span>
            <span>
              Salida
              <strong class="mono">{{ trabajador.salida ?? 'sin salida' }}</strong>
            </span>
          </p>

          <ul class="marcas">
            <li
              v-for="marca in trabajador.marcas"
              :key="marca.id"
              class="marca-fila marca-fila--admin"
            >
              <span class="marca-fila__hora">
                <time :datetime="marca.servidorUtc">{{ marca.horaLocal }}</time>
              </span>
              <span class="marca-fila__tipo">
                {{ marca.etiqueta }}
                <template v-if="marca.corrigeA"> · corrección</template>
              </span>
              <span class="marca-fila__meta">
                <span>{{ marca.origen === 'terminal' ? 'terminal' : 'web' }}</span>
                <span>{{ marca.centro }}</span>
              </span>
              <span
                class="marca-fila__sello"
                :class="{ 'marca-fila__sello--cola': selloMostrado(marca.sello, selladoActivo) !== 'sellada' }"
              >
                {{ textoSello(marca) }}
              </span>
            </li>
          </ul>
        </section>
      </div>

      <section v-if="sinMarcas.length > 0" class="mt-5" aria-labelledby="titulo-sin-marcas">
        <h2 id="titulo-sin-marcas" class="rotulo">Sin marcas hoy</h2>
        <ul class="lista-simple mt-2">
          <li v-for="trabajador in sinMarcas" :key="trabajador.codigo">
            {{ trabajador.nombre }}
            <span class="mono fila-admin__codigo">{{ trabajador.codigo }}</span>
            <template v-if="trabajador.ultima">
              · última marca el {{ trabajador.ultima.dia }} a las
              <strong class="mono">{{ trabajador.ultima.horaLocal }}</strong>
            </template>
          </li>
        </ul>
      </section>

      <p class="mt-5">
        <NuxtLink to="/admin/informe" class="boton-secundario boton-secundario--ancho">
          <span class="boton-secundario__texto">Ver las horas del periodo</span>
        </NuxtLink>
      </p>
    </div>
  </main>

  <main v-else id="principal" tabindex="-1" class="pantalla">
    <ProblemaApi
      v-if="problema"
      :problema="problema"
      titulo="No se pudieron leer los turnos del día"
      que-falta="no se ha podido saber qué turnos hay hoy"
    />
    <p v-if="problema" class="mt-4">
      <NuxtLink :to="aEntrar">Entrar con una cuenta</NuxtLink>
    </p>
  </main>
</template>
