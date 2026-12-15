<script setup lang="ts">
/**
 * Las marcas del trabajador en el periodo, con las correcciones a la vista y su motivo.
 * Sirve para lo que sirve un checador: poder demostrar qué pasó.
 *
 * Las marcas, sus huellas y su estado de sello vienen del libro por el API; aquí no se
 * calcula ni se completa ninguna.
 */
import type { Correccion, EstadoApi, ProblemaApi } from '~~/server/utils/contrato'
import { diaLargo, llaveDia } from '~/utils/formato'
import { TEXTO_SELLO_DE_PRUEBAS } from '~/utils/sello'

const { data: resultado } = await useEstadoPhp('mis-marcas')

const estado = computed<EstadoApi | null>(() =>
  resultado.value && 'estado' in resultado.value ? resultado.value.estado : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

if (estado.value && !estado.value.trabajador) {
  await navigateTo('/entrar?motivo=sesion', { redirectCode: 302 })
}

const zona = computed(() => estado.value?.servidor.zona ?? 'America/Mexico_City')
const periodo = computed(() => estado.value?.periodo ?? [])
/** Sin PSC contratado no hay sello de verdad: lo que hay es de pruebas y se dice arriba. */
const selladoActivo = computed(() => estado.value?.sellado.activo ?? false)

/** Las correcciones cuelgan de la marca que corrigen, no viven sueltas. */
const correccionesPorMarca = computed(() => {
  const mapa = new Map<string, Correccion[]>()
  for (const m of periodo.value) {
    if (!m.corrigeA) continue
    const lista = mapa.get(m.corrigeA) ?? []
    lista.push(m)
    mapa.set(m.corrigeA, lista)
  }
  return mapa
})

const visibles = computed(() => periodo.value.filter((m) => !m.corrigeA))

const dias = computed(() => {
  const grupos: { llave: string; marcas: Correccion[] }[] = []
  for (const m of visibles.value) {
    const llave = llaveDia(m.servidorUtc, zona.value)
    const ultimo = grupos[grupos.length - 1]
    if (ultimo && ultimo.llave === llave) ultimo.marcas.push(m)
    else grupos.push({ llave, marcas: [m] })
  }
  return grupos
})

useHead({ title: 'Mis marcas · OpenClockIn' })
</script>

<template>
  <main v-if="estado && estado.trabajador" id="principal" tabindex="-1" class="pantalla">
    <header>
      <h1>Mis marcas</h1>
      <p class="nota mt-2">
        {{ estado.trabajador.nombre }} · {{ estado.centro?.nombre }} · las últimas
        {{ visibles.length }} marcas del periodo
      </p>
    </header>

    <p class="nota mt-3">
      Las correcciones no borran nada: aparecen debajo de la marca corregida, con quién las hizo y
      por qué.
    </p>

    <p v-if="!selladoActivo" class="nota mt-3">{{ TEXTO_SELLO_DE_PRUEBAS }}</p>

    <div v-if="dias.length > 0" class="periodo">
      <section v-for="dia in dias" :key="dia.llave" :aria-labelledby="`dia-${dia.llave}`">
        <h2 :id="`dia-${dia.llave}`" class="dia__titulo">
          {{ diaLargo(dia.marcas[0]!.servidorUtc, zona) }}
        </h2>
        <ul class="marcas">
          <MarcaFila
            v-for="m in dia.marcas"
            :key="m.id"
            :marca="m"
            :correcciones="correccionesPorMarca.get(m.id) ?? []"
            :zona="zona"
            :sellado-activo="selladoActivo"
          />
        </ul>
      </section>
    </div>

    <p v-else class="aviso mt-5">
      Todavía no hay marcas en este periodo. Cuando fiche la primera aparecerá aquí con su hora, su
      huella y su sello.
    </p>

    <p class="mt-6">
      <NuxtLink to="/fichar">Volver a fichar</NuxtLink>
    </p>
  </main>

  <ProblemaApi v-else-if="problema" :problema="problema" />
</template>
