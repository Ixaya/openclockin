<script setup lang="ts">
/**
 * El formulario de fichaje. Es HTML de verdad: `method="post"` con sus campos
 * ocultos, así que funciona con JavaScript apagado. Con JavaScript sólo cambia
 * el texto del botón mientras se envía — la garantía contra el doble envío es
 * del servidor (token de idempotencia + ventana de 60 s).
 */
import { computed, ref } from 'vue'
import type { Accion } from '~~/server/utils/contrato'

const props = defineProps<{
  accion: Accion
  formulario: { csrf: string; idem: string; destino: string } | null
  /**
   * A dónde se envía el formulario. El API dice `/fichar` para todas sus superficies; el
   * terminal del demo tiene que mandarlo a su propia ruta, que es la que devuelve la marca a
   * la pantalla del centro. Sin `destino` se usa el del API, tal cual.
   */
  destino?: string
}>()

const enviando = ref(false)

function alEnviar(): void {
  enviando.value = true
}

const esPrincipal = computed(() => props.accion.principal)
const accionDelFormulario = computed(() => props.destino ?? props.formulario?.destino ?? '/fichar')

const sub = computed(() => {
  if (enviando.value) return 'Enviando…'
  // No se promete el sello antes de pulsar: con el PSC caído la marca se guarda igual y se
  // sella más tarde, y esto es lo que la pantalla tiene que decir.
  return esPrincipal.value ? 'Hora del servidor · se guarda ya' : props.accion.detalle
})
</script>

<template>
  <form
    method="post"
    :action="accionDelFormulario"
    :class="['fichaje-form', { 'fichaje-form--principal': esPrincipal }]"
    @submit="alEnviar"
  >
    <input type="hidden" name="_csrf" :value="formulario?.csrf ?? ''" />
    <input type="hidden" name="_idem" :value="formulario?.idem ?? ''" />
    <input type="hidden" name="tipo" :value="accion.tipo" />

    <button
      v-if="esPrincipal"
      type="submit"
      class="boton-fichar"
      :data-enviando="enviando ? 'true' : 'false'"
      :aria-busy="enviando"
    >
      <span class="boton-fichar__texto">{{ accion.etiqueta }}</span>
      <span class="boton-fichar__sub">{{ sub }}</span>
    </button>

    <button
      v-else
      type="submit"
      class="boton-secundario"
      :data-enviando="enviando ? 'true' : 'false'"
      :aria-busy="enviando"
    >
      <span class="boton-secundario__texto">{{ accion.etiqueta }}</span>
      <span class="boton-secundario__sub">{{ sub }}</span>
    </button>
  </form>
</template>
