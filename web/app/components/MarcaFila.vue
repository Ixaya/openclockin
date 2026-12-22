<script setup lang="ts">
/**
 * Un renglón de marca. Si la marca fue corregida, se ve tal cual y debajo
 * aparece la corrección con su autor y su motivo: nada se borra, nada se edita.
 */
import type { Correccion } from '~~/server/utils/contrato'
import { horaLocal, huellaCorta } from '~/utils/formato'

const props = defineProps<{
  marca: Correccion
  correcciones: Correccion[]
  zona: string
}>()

const tieneCorreccion = computed(() => props.correcciones.length > 0)
</script>

<template>
  <li class="marca-fila" :class="{ 'marca-fila--corregida': tieneCorreccion }">
    <span class="marca-fila__hora">
      <time :datetime="marca.servidorUtc">{{ horaLocal(marca.servidorUtc, zona) }}</time>
    </span>
    <span class="marca-fila__tipo">
      {{ marca.etiqueta }}
      <template v-if="tieneCorreccion"> · corregida</template>
    </span>

    <span class="marca-fila__meta">
      <span>{{ marca.origen === 'terminal' ? 'terminal' : marca.origen === 'api' ? 'API' : 'web' }}</span>
      <span v-if="marca.alternativa" class="marca-fila__alternativa">
        alternativa<template v-if="marca.desvioRelojSegundos">
          · reloj {{ marca.desvioRelojSegundos > 0 ? '+' : '' }}{{ marca.desvioRelojSegundos }} s</template
        >
      </span>
      <span class="mono" :title="marca.hash">{{ huellaCorta(marca.hash) }}</span>
    </span>

    <span
      class="marca-fila__sello"
      :class="{ 'marca-fila__sello--cola': marca.sello.estado === 'en_cola' }"
    >
      {{ marca.sello.estado === 'sellada' ? 'Sellada' : 'En cola de sellado' }}
    </span>

    <div v-for="c in correcciones" :key="c.id" class="correccion">
      <p>
        <strong>Corrección</strong> a las
        <time class="mono" :datetime="c.servidorUtc">{{ horaLocal(c.servidorUtc, zona) }}</time>
        · {{ c.autor }}
      </p>
      <p>Motivo: {{ c.motivo }}</p>
      <p class="nota">
        La marca corregida sigue existiendo con su huella y su sello; la corrección es otra marca,
        con la suya.
      </p>
    </div>
  </li>
</template>
