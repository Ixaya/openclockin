<script setup lang="ts">
/**
 * Las tres secciones del portal administrativo, con la que se está mirando marcada.
 *
 * Es un `nav` de verdad y no un adorno: sin JavaScript también se navega entre las tres
 * pantallas, que es como se recorre el demo desde un móvil.
 */
const props = defineProps<{ actual: 'hoy' | 'turnos' | 'informe' }>()

const secciones = [
  { id: 'hoy' as const, ruta: '/admin', texto: 'Quién está fichado' },
  { id: 'turnos' as const, ruta: '/admin/turnos', texto: 'Turnos del día' },
  { id: 'informe' as const, ruta: '/admin/informe', texto: 'Informe de horas' }
]
</script>

<template>
  <nav class="nav-admin" aria-label="Secciones del panel">
    <ul>
      <li v-for="seccion in secciones" :key="seccion.id">
        <NuxtLink
          :to="seccion.ruta"
          :aria-current="seccion.id === props.actual ? 'page' : undefined"
        >
          {{ seccion.texto }}
        </NuxtLink>
      </li>
    </ul>
  </nav>
</template>
