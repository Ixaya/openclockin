<script setup lang="ts">
/**
 * El API no contestó lo que la pantalla necesita. Se dice con su código, sin adornos: una
 * marca que no se pudo leer no es una marca que no existe.
 *
 * El título y lo que no se pudo leer se pueden cambiar porque el portal administrativo no
 * pide «el estado del fichaje» sino el día de todo el equipo. Lo que no cambia es el resto:
 * el código del API y el hecho de que la pantalla no inventa nada.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'

const props = withDefaults(
  defineProps<{ problema: ProblemaApi; titulo?: string; queFalta?: string }>(),
  {
    titulo: 'No se pudo leer el estado del fichaje',
    queFalta: 'no se ha podido saber qué marcas hay ni qué toca ahora'
  }
)

const codigo = computed(() =>
  props.problema.codigo > 0 ? `HTTP ${props.problema.codigo}` : 'sin respuesta'
)
</script>

<template>
  <section class="aviso" role="alert" aria-live="assertive">
    <h1>{{ titulo }}</h1>
    <p>
      El servidor de fichaje contestó: <strong>{{ codigo }}</strong>. {{ queFalta }}, así que
      esta pantalla no inventa nada.
    </p>
    <p class="nota">{{ problema.mensaje }}</p>
    <p class="nota">
      Si el problema sigue, avisa a quien administre el centro de trabajo: el fichaje no se ha
      perdido, está en el servidor.
    </p>
  </section>
</template>
