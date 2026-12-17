<script setup lang="ts">
/**
 * Quién está fichado hoy: la lista de trabajadores de la base con su estado del día y la hora
 * de su última marca.
 *
 * Los datos los da el API (`/api/admin/portal`), que los lee del libro; esta pantalla no
 * habla con PostgreSQL ni decide la hora. El estado —en turno o sin turno— y las horas las
 * calcula él: aquí sólo se pinta lo que contestó, y si no contestó se dice.
 *
 * Se renderiza en el servidor: con JavaScript desactivado la lista se lee igual.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'
import type { PortalApi, ResultadoPortal } from '~~/server/utils/portal'
import { diaCorto, diaLargo } from '~/utils/formato'

const { data: resultado } = await useAsyncData<ResultadoPortal>('admin-portal-hoy', () =>
  // `useRequestFetch` reenvía la cookie de quien mira: la sesión es suya y el API decide
  // con ella (401 sin sesión, 403 si el rol no lee el portal). Sin esa cookie, el panel
  // tendría que entrar con una cuenta propia, que es justo lo que no se hace.
  useRequestFetch()<ResultadoPortal>('/api/admin/portal', { ignoreResponseError: true })
)

const portal = computed<PortalApi | null>(() =>
  resultado.value && 'portal' in resultado.value ? resultado.value.portal : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

const zona = computed(() => portal.value?.servidor.zona ?? 'America/Mexico_City')
/** El día y la hora del servidor, no los del dispositivo de quien mira. */
const hoy = computed(() => (portal.value ? diaLargo(portal.value.servidor.ahoraUtc, zona.value) : ''))

// Navegando con el navegador no hay petición de `/admin`, así que el middleware de la puerta
// no corta: el `401` del API se traduce aquí al mismo destino que la carga dura.
const { aEntrar, sinSesionALaPuerta } = usePuertaPanel()
await sinSesionALaPuerta(problema.value)

useHead({ title: 'Panel administrativo · OpenClockIn' })
</script>

<template>
  <main v-if="portal" id="principal" tabindex="-1" class="pantalla">
    <div class="portal">
      <p class="rotulo">Panel administrativo · demo</p>
      <h1 class="mt-1">Hoy en el centro</h1>
      <p class="nota mt-2">
        {{ hoy }}<template v-if="portal.centro"> · {{ portal.centro.nombre }}</template> · datos
        sintéticos de demostración
      </p>

      <NavegacionAdmin actual="hoy" />

      <dl class="resumen-admin mt-4">
        <div>
          <dt>Trabajadores</dt>
          <dd class="mono">{{ portal.totales.trabajadores }}</dd>
        </div>
        <div>
          <dt>En turno</dt>
          <dd class="mono">{{ portal.totales.enTurno }}</dd>
        </div>
        <div>
          <dt>Marcas de hoy</dt>
          <dd class="mono">{{ portal.totales.marcas }}</dd>
        </div>
      </dl>

      <section class="mt-5" aria-labelledby="titulo-trabajadores">
        <h2 id="titulo-trabajadores" class="rotulo">Trabajadores de la base</h2>

        <ul class="lista-admin mt-2">
          <li v-for="trabajador in portal.trabajadores" :key="trabajador.codigo" class="fila-admin">
            <p class="fila-admin__persona">
              <span class="fila-admin__nombre">{{ trabajador.nombre }}</span>
              <span class="fila-admin__codigo mono">{{ trabajador.codigo }}</span>
            </p>

            <p class="fila-admin__estado">
              <span
                class="etiqueta-estado"
                :class="
                  trabajador.enCurso ? 'etiqueta-estado--corriendo' : 'etiqueta-estado--fuera'
                "
              >
                {{ trabajador.enCurso ? 'En turno' : 'Sin turno' }}
              </span>
              <span v-if="!trabajador.activo" class="fila-admin__baja"> · dada de baja</span>
            </p>

            <p class="fila-admin__dato">
              <template v-if="trabajador.ultima">
                Última marca:
                <strong class="mono">{{ trabajador.ultima.horaLocal }}</strong>
                {{ trabajador.ultima.etiqueta }}
                <span class="nota">
                  ({{
                    trabajador.ultima.dia === portal.dia
                      ? 'hoy'
                      : diaCorto(trabajador.ultima.servidorUtc, zona)
                  }})
                </span>
              </template>
              <template v-else>Sin marcas todavía</template>
            </p>
          </li>
        </ul>
      </section>

      <p class="nota mt-5">
        El estado del turno se deriva de las marcas del libro: una entrada sin salida es un turno
        en curso, y una persona sin marcas hoy está fuera. Aquí no hay horas trabajadas; las del
        periodo están en el <NuxtLink to="/admin/informe">informe</NuxtLink>.
      </p>

      <p class="mt-4">
        <NuxtLink to="/admin/turnos" class="boton-secundario boton-secundario--ancho">
          <span class="boton-secundario__texto">Ver los turnos del día, marca a marca</span>
        </NuxtLink>
      </p>
    </div>
  </main>

  <main v-else id="principal" tabindex="-1" class="pantalla">
    <ProblemaApi
      v-if="problema"
      :problema="problema"
      titulo="No se pudo leer el panel administrativo"
      que-falta="no se ha podido saber quién está fichado hoy"
    />
    <p v-if="problema" class="mt-4">
      <NuxtLink :to="aEntrar">Entrar con una cuenta</NuxtLink>
    </p>
  </main>
</template>
