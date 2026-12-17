<script setup lang="ts">
/**
 * Horas por empleado en el periodo, con sus días y sus incidencias.
 *
 * Los números son del API (`/api/informe`, la pieza del informe): esta pantalla no suma ni
 * redondea ni rellena nada. Un día con entrada y sin salida aparece como incidencia y suma
 * cero — el informe no adivina a qué hora se fue nadie.
 *
 * El formulario es un `GET` normal: se puede pedir un periodo con JavaScript desactivado, y
 * el rango que se está viendo está escrito en la pantalla porque lo devuelve el API.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'
import type { InformeApi, ResultadoInforme } from '~~/server/utils/portal'
import { duracion } from '~/utils/formato'

const ruta = useRoute()
const texto = (valor: unknown): string => (typeof valor === 'string' ? valor : '')

const desde = computed(() => texto(ruta.query.desde))
const hasta = computed(() => texto(ruta.query.hasta))
const periodo = computed(() => texto(ruta.query.periodo))

const { data: resultado } = await useAsyncData<ResultadoInforme>(
  `admin-informe:${desde.value}:${hasta.value}:${periodo.value}`,
  () =>
    // La cookie de quien mira viaja al API; el alcance por rol lo decide él.
    useRequestFetch()<ResultadoInforme>('/api/admin/informe', {
      query: {
        desde: desde.value || undefined,
        hasta: hasta.value || undefined,
        periodo: periodo.value || undefined
      },
      ignoreResponseError: true
    })
)

const informe = computed<InformeApi | null>(() =>
  resultado.value && 'informe' in resultado.value ? resultado.value.informe : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

/** La descarga del mismo informe, en CSV, con el rango que se está viendo. */
const parametrosCsv = computed(() => {
  const busqueda = new URLSearchParams()
  if (informe.value) {
    busqueda.set('desde', informe.value.periodo.desde)
    busqueda.set('hasta', informe.value.periodo.hasta)
  }
  return `?${busqueda.toString()}`
})

const PRESETS: Record<string, string> = {
  semana: 'la semana en curso',
  quincena: 'la quincena en curso',
  mes: 'el mes en curso',
  personalizado: 'el rango pedido'
}

function etiquetaIncidencia(tipo: string): string {
  return informe.value?.incidencias_etiqueta[tipo] ?? tipo
}

// Sin petición de `/admin/informe` no hay middleware que corte: el `401` del API se traduce
// aquí al mismo destino que la carga dura.
const { aEntrar, sinSesionALaPuerta } = usePuertaPanel()
await sinSesionALaPuerta(problema.value)

useHead({ title: 'Informe de horas · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div class="portal">
      <p class="rotulo">Panel administrativo · demo</p>
      <h1 class="mt-1">Informe de horas</h1>
      <p class="nota mt-2">
        Tiempo trabajado por persona en un periodo, con los días y las incidencias. Datos
        sintéticos de demostración.
      </p>

      <NavegacionAdmin actual="informe" />

      <form method="get" action="/admin/informe" class="form-periodo mt-5">
        <div class="campo">
          <label for="informe-desde">Desde</label>
          <input
            id="informe-desde"
            name="desde"
            type="date"
            :value="informe?.periodo.desde ?? desde"
            required
          />
        </div>
        <div class="campo">
          <label for="informe-hasta">Hasta</label>
          <input
            id="informe-hasta"
            name="hasta"
            type="date"
            :value="informe?.periodo.hasta ?? hasta"
            required
          />
        </div>
        <p>
          <button type="submit" class="boton-secundario">
            <span class="boton-secundario__texto">Ver el periodo</span>
          </button>
        </p>
      </form>

      <template v-if="informe">
        <p class="periodo-cabecera mt-5">
          Del <strong class="mono">{{ informe.periodo.desde }}</strong> al
          <strong class="mono">{{ informe.periodo.hasta }}</strong> ·
          {{ PRESETS[informe.periodo.preset] ?? informe.periodo.preset }} ·
          <strong class="mono">{{ informe.periodo.zona }}</strong>
        </p>

        <dl class="resumen-admin mt-4">
          <div>
            <dt>Trabajadores</dt>
            <dd class="mono">{{ informe.totales.trabajadores }}</dd>
          </div>
          <div>
            <dt>Días del periodo</dt>
            <dd class="mono">{{ informe.totales.dias }}</dd>
          </div>
          <div>
            <dt>Incidencias</dt>
            <dd class="mono">{{ informe.totales.incidencias }}</dd>
          </div>
          <div>
            <dt>Total trabajado</dt>
            <dd class="mono">{{ duracion(informe.totales.segundos) }}</dd>
          </div>
        </dl>

        <p class="nota mt-3">
          El informe muestra tiempo trabajado e incidencias; no clasifica horas extra ni calcula
          nómina. Si un día tiene entrada y no tiene salida, sale como incidencia: no se rellena a
          ocho horas.
        </p>

        <p v-if="informe.trabajadores.length === 0" class="aviso mt-5">
          En este periodo no hay ninguna marca vigente, así que no hay horas que enseñar. No se
          rellena con ceros de personas que quizá ya no existen.
        </p>

        <div v-else class="informe-admin mt-5">
          <section
            v-for="trabajador in informe.trabajadores"
            :key="trabajador.codigo"
            class="tarjeta"
            :aria-labelledby="`trabajador-${trabajador.codigo}`"
          >
            <div class="turno__cabecera">
              <h2 :id="`trabajador-${trabajador.codigo}`" class="turno-admin__nombre">
                {{ trabajador.nombre }}
                <span class="fila-admin__codigo mono">{{ trabajador.codigo }}</span>
              </h2>
              <p class="informe-admin__total">
                <strong class="mono">{{ trabajador.hhmm }}</strong>
                <span class="nota"> ({{ trabajador.horas }} h)</span>
              </p>
            </div>

            <p class="nota mt-1">
              {{ trabajador.dias_con_marca }} de {{ trabajador.dias.length }} días con marca ·
              {{ trabajador.incidencias }} incidencias<template v-if="trabajador.centros">
                · centro {{ trabajador.centros }}</template
              >
            </p>

            <ul class="dias-admin mt-3">
              <li v-for="dia in trabajador.dias" :key="dia.dia" class="dia-admin">
                <p class="dia-admin__dia">
                  <time class="mono" :datetime="dia.dia">{{ dia.dia }}</time>
                </p>
                <p class="dia-admin__horas">
                  <span v-if="dia.entrada || dia.salida">
                    <span class="mono">{{ dia.entrada ?? '—' }}</span>
                    →
                    <span class="mono">{{ dia.salida ?? 'sin salida' }}</span>
                  </span>
                  <span v-else class="nota">sin marcas</span>
                </p>
                <p class="dia-admin__total mono">{{ dia.hhmm }}</p>
                <ul v-if="dia.incidencias.length > 0" class="dia-admin__incidencias">
                  <li v-for="(incidencia, indice) in dia.incidencias" :key="indice">
                    <strong>{{ etiquetaIncidencia(incidencia.tipo) }}</strong> ·
                    {{ incidencia.detalle }}
                  </li>
                </ul>
              </li>
            </ul>
          </section>
        </div>

        <p class="mt-5">
          <a :href="`/admin/informe.csv${parametrosCsv}`" class="boton-secundario">
            <span class="boton-secundario__texto">Descargar el periodo en CSV</span>
            <span class="boton-secundario__sub">
              UTF-8, separador «;» y coma decimal: se abre en una hoja de cálculo en español.
            </span>
          </a>
        </p>
      </template>

      <ProblemaApi
        v-else-if="problema"
        :problema="problema"
        titulo="No se pudo leer el informe de horas"
        que-falta="no se ha podido saber cuántas horas hay en el periodo"
      />
      <p v-if="problema" class="mt-4">
        <NuxtLink :to="aEntrar">Entrar con una cuenta</NuxtLink>
      </p>
    </div>
  </main>
</template>
