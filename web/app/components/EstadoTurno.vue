<script setup lang="ts">
/**
 * Estado del turno en curso. La cifra sale del servidor y, con JavaScript,
 * avanza cada segundo midiendo una sola vez el desfase con el reloj del
 * dispositivo. Sin JavaScript muestra el valor de la carga y lo dice.
 */
import { computed } from 'vue'
import type { EstadoTurnoApi, MarcaApi } from '~~/server/utils/estado'
import { duracion, horaLocal, diaCorto } from '~/utils/formato'
import { useReloj } from '~/composables/useReloj'

const props = defineProps<{
  turno: EstadoTurnoApi | null
  ultima: MarcaApi | null
  ahoraUtc: string
  zona: string
}>()

const { referencia, ahoraMs } = useReloj(props.ahoraUtc)

const corriendo = computed(
  () => !!props.turno && !props.turno.enComida && !props.turno.enPausa
)

const segundos = computed(() => {
  if (!props.turno) return 0
  const extra = corriendo.value ? Math.max(0, (ahoraMs.value - referencia) / 1000) : 0
  return props.turno.trabajadoSeg + extra
})

const estado = computed(() => {
  if (!props.turno) return null
  if (props.turno.enComida) return { texto: 'En comida', clase: 'etiqueta-estado--pausa' }
  if (props.turno.enPausa) return { texto: 'En pausa', clase: 'etiqueta-estado--pausa' }
  return { texto: 'En curso', clase: 'etiqueta-estado--corriendo' }
})

const inicio = computed(() => (props.turno ? horaLocal(props.turno.inicioUtc, props.zona) : ''))
const ultimaHora = computed(() =>
  props.ultima ? horaLocal(props.ultima.servidorUtc, props.zona) : ''
)
const ultimaDia = computed(() =>
  props.ultima ? diaCorto(props.ultima.servidorUtc, props.zona) : ''
)
</script>

<template>
  <section class="tarjeta" aria-labelledby="titulo-turno">
    <div class="turno__cabecera">
      <h2 id="titulo-turno">{{ turno ? 'Turno en curso' : 'Sin turno abierto' }}</h2>
      <span v-if="estado" class="etiqueta-estado" :class="estado.clase">{{ estado.texto }}</span>
    </div>

    <template v-if="turno">
      <p class="turno__cifra">
        <span class="oculto-visual">Tiempo trabajado: </span>{{ duracion(segundos) }}
      </p>
      <p class="turno__linea">
        Entrada a las
        <time class="mono" :datetime="turno.inicioUtc">{{ inicio }}</time>
      </p>
      <p class="nota">Se cuenta desde la entrada; la comida y las pausas no suman.</p>
      <noscript>
        <p class="nota">Sin JavaScript la cifra es la de la carga de la página; recarga para verla al día.</p>
      </noscript>
    </template>

    <template v-else>
      <p class="turno__linea">
        <template v-if="ultima">
          Última marca:
          <strong>{{ ultima.etiqueta }}</strong> a las
          <time class="mono" :datetime="ultima.servidorUtc">{{ ultimaHora }}</time>
          <span class="nota">({{ ultimaDia }})</span>.
        </template>
        <template v-else> Todavía no hay marcas de este trabajador. </template>
      </p>
      <p class="nota">Al fichar entrada el turno se abre con la hora del servidor.</p>
    </template>
  </section>
</template>
