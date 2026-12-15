<script setup lang="ts">
/**
 * El API no contestó lo que la pantalla necesita. Se dice con su código, sin adornos: una
 * marca que no se pudo leer no es una marca que no existe.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'

const props = defineProps<{ problema: ProblemaApi }>()

const codigo = computed(() =>
  props.problema.codigo > 0 ? `HTTP ${props.problema.codigo}` : 'sin respuesta'
)
</script>

<template>
  <section class="aviso" role="alert" aria-live="assertive">
    <h1>No se pudo leer el estado del fichaje</h1>
    <p>
      El servidor de fichaje contestó: <strong>{{ codigo }}</strong>. No se ha podido saber qué
      marcas hay ni qué toca ahora, así que esta pantalla no inventa ninguna.
    </p>
    <p class="nota">{{ problema.mensaje }}</p>
    <p class="nota">
      Si el problema sigue, avisa a quien administre el centro de trabajo: el fichaje no se ha
      perdido, está en el servidor.
    </p>
  </section>
</template>
