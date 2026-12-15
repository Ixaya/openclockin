<script setup lang="ts">
/**
 * El sello, dicho sin adornos.
 *
 * «Sellada» sólo si el token lo emitió un PSC contratado. Mientras la marca esté en cola —o
 * cuando el token salió del transporte de pruebas (`sellado.activo = false`, como en este
 * demo, que no tiene PSC)— la pantalla dice «Sello de pruebas» con el texto literal y no
 * promete nada que el producto no pueda sostener.
 */
import { computed } from 'vue'
import type { Marca } from '~~/server/utils/contrato'
import { horaLocalSeg } from '~/utils/formato'
import { selloMostrado, TEXTO_SELLO_DE_PRUEBAS } from '~/utils/sello'

const props = defineProps<{
  sello: Marca['sello']
  zona: string
  /** `estado.sellado.activo` del API: hay PSC contratado, no un transporte de pruebas. */
  selladoActivo: boolean
}>()

const como = computed(() => selloMostrado(props.sello, props.selladoActivo))
const sellada = computed(() => como.value === 'sellada')
const enCola = computed(() => como.value === 'en_cola')
const emitido = computed(() =>
  props.sello.selloUtc ? horaLocalSeg(props.sello.selloUtc, props.zona) : ''
)
</script>

<template>
  <div class="sello" :class="sellada ? 'sello--sellada' : 'sello--pruebas'" role="status">
    <template v-if="sellada">
      <p class="sello__etiqueta">Sellada</p>
      <p class="sello__detalle">
        El PSC selló este registro a las
        <time class="mono" :datetime="sello.selloUtc ?? ''">{{ emitido }}</time>. El sello acredita
        que el registro existía, con este contenido, desde ese instante y que no se alteró después. La
        hora del fichaje es otra: la pone el servidor y el sello no la ratifica.
      </p>
    </template>

    <p v-else class="sello__pruebas">{{ TEXTO_SELLO_DE_PRUEBAS }}</p>

    <dl v-if="sello.estado === 'sellada'" class="sello__datos">
      <div>
        <dt>Folio</dt>
        <dd class="mono">{{ sello.folio }}</dd>
      </div>
      <div>
        <dt>Política</dt>
        <dd class="mono">{{ sello.politica }}</dd>
      </div>
    </dl>
    <p v-else-if="enCola" class="sello__datos nota">
      Intentos de sellado: {{ sello.intentos }}.
    </p>
  </div>
</template>
