<script setup lang="ts">
/**
 * El sello, dicho sin adornos. «Sellada» sólo si el PSC contestó; si no, «en cola
 * de sellado», con lo que eso significa: guardada sí, con constancia todavía no.
 */
import { computed } from 'vue'
import type { Marca } from '~~/server/utils/contrato'
import { horaLocalSeg } from '~/utils/formato'

const props = defineProps<{
  sello: Marca['sello']
  zona: string
}>()

const sellada = computed(() => props.sello.estado === 'sellada')
const emitido = computed(() =>
  props.sello.selloUtc ? horaLocalSeg(props.sello.selloUtc, props.zona) : ''
)
</script>

<template>
  <div class="sello" :class="sellada ? 'sello--sellada' : 'sello--en_cola'" role="status">
    <p class="sello__etiqueta">{{ sellada ? 'Sellada' : 'En cola de sellado' }}</p>

    <p v-if="sellada" class="sello__detalle">
      El PSC selló este registro a las
      <time class="mono" :datetime="sello.selloUtc ?? ''">{{ emitido }}</time>. El sello acredita
      que el registro existía, con este contenido, desde ese instante y que no se alteró después. La
      hora del fichaje es otra: la pone el servidor y el sello no la ratifica.
    </p>
    <p v-else class="sello__detalle">
      La marca está guardada, pero <strong>todavía no hay constancia</strong>: se sellará cuando el
      PSC responda. La hora registrada es la del servidor y no cambia.
    </p>

    <dl v-if="sellada" class="sello__datos">
      <div>
        <dt>Folio</dt>
        <dd class="mono">{{ sello.folio }}</dd>
      </div>
      <div>
        <dt>Política</dt>
        <dd class="mono">{{ sello.politica }}</dd>
      </div>
    </dl>
    <p v-else class="sello__datos nota">
      Intentos de sellado: {{ sello.intentos }}.
    </p>
  </div>
</template>
