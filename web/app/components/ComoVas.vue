<script setup lang="ts">
/**
 * «Cómo vas»: el estado del turno en palabras y las dos cifras del día.
 *
 * Es la pantalla de llegada de quien entra a trabajar, así que responde sin un clic: si hay
 * turno abierto y desde cuándo, cuánto lleva el turno y cuánto suma hoy. Todo sale de la hora
 * del servidor; con JavaScript las cifras avanzan cada segundo midiendo **una sola vez** el
 * desfase con el reloj del dispositivo. Sin JavaScript muestran el valor de la carga y lo dicen.
 *
 * El acumulado del día es la **suma de los tramos** que el libro dejó escritos, no una jornada:
 * no se clasifican horas ni se afirma nada que no esté en las marcas.
 */
import { computed } from 'vue'
import type { Correccion, EstadoTurno, Marca } from '~~/server/utils/contrato'
import { duracion, horaLocal, diaCorto, llaveDia } from '~/utils/formato'
import { segundosDeTramos } from '~/utils/jornada'
import { useReloj } from '~/composables/useReloj'

const props = defineProps<{
  turno: EstadoTurno | null
  ultima: Marca | null
  ahoraUtc: string
  zona: string
  /** Día del centro según el servidor (`servidor.dia`): el que cuenta para «hoy». */
  dia: string
  /** Las marcas del periodo que devolvió el API: de ahí salen los tramos de hoy. */
  periodo: Correccion[]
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

/**
 * La respuesta a «cómo vas», en palabras y con la hora del servidor: «Sin turno»,
 * «Trabajando desde las 09:02», «En comida desde las 13:00». En comida y en pausa la hora es
 * la de la marca que abrió la pausa, no la de la entrada del turno.
 */
const frase = computed(() => {
  const turno = props.turno
  if (!turno) return 'Sin turno'
  if (turno.enComida || turno.enPausa) {
    const desde = props.ultima ? props.ultima.servidorUtc : turno.inicioUtc
    const hora = horaLocal(desde, props.zona)
    return turno.enComida ? `En comida desde las ${hora}` : `En pausa desde las ${hora}`
  }
  return `Trabajando desde las ${horaLocal(turno.inicioUtc, props.zona)}`
})

/** Las marcas de hoy que el API ya devolvió (una corrección no es tiempo). */
const deHoy = computed(() =>
  props.periodo.filter(
    (marca) => marca.corrigeA == null && llaveDia(marca.servidorUtc, props.zona) === props.dia
  )
)

/** Tiempo que cuenta hoy: la suma de los tramos del día, con el tramo abierto en vivo. */
const acumulado = computed(() => {
  const deLasMarcas = segundosDeTramos(deHoy.value, props.ahoraUtc)
  const extra = corriendo.value ? Math.max(0, (ahoraMs.value - referencia) / 1000) : 0
  return deLasMarcas + extra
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
  <section class="tarjeta" aria-labelledby="titulo-como-vas">
    <h2 id="titulo-como-vas">Cómo vas</h2>

    <p class="comovas__frase">{{ frase }}</p>

    <template v-if="turno">
      <p class="comovas__cifra">
        <span class="comovas__rotulo">En este turno</span>
        <span class="comovas__valor">{{ duracion(segundos) }}</span>
      </p>
      <p class="turno__linea">
        Entrada a las
        <time class="mono" :datetime="turno.inicioUtc">{{ inicio }}</time>
      </p>
    </template>

    <p class="comovas__cifra comovas__cifra--hoy">
      <span class="comovas__rotulo">Acumulado hoy</span>
      <span class="comovas__valor">{{ duracion(acumulado) }}</span>
    </p>

    <!-- El aviso va como texto suelto, sin elementos dentro: con JavaScript el analizador HTML deja
         el contenido de `<noscript>` como texto crudo y un `<p>` dentro desajustaba la hidratación. -->
    <template v-if="turno">
      <noscript class="nota">Sin JavaScript la cifra es la de la carga de la página; recarga para verla al día.</noscript>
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
