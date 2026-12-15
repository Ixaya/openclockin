<script setup lang="ts">
/**
 * Cascarón de la aplicación. En el terminal fijo no hay navegación: el
 * trabajador no debe poder irse a otra pantalla desde el aparato del centro.
 */
const ruta = useRoute()
const esTerminal = computed(() => ruta.path.startsWith('/t/'))
</script>

<template>
  <div class="app">
    <a class="saltar" href="#principal">Saltar al contenido</a>

    <header class="barra">
      <div class="contenedor barra__fila">
        <NuxtLink to="/fichar" class="marca">
          <img src="/marca/ixaya.svg" alt="" width="28" height="28" />
          <span>OpenClockIn</span>
        </NuxtLink>

        <nav v-if="!esTerminal" class="barra__nav" aria-label="Principal">
          <NuxtLink to="/fichar">Fichar</NuxtLink>
          <NuxtLink to="/mis-marcas">Mis marcas</NuxtLink>
          <NuxtLink to="/entrar">Entrar</NuxtLink>
        </nav>
      </div>
    </header>

    <NuxtPage />

    <footer class="pie">
      <div class="contenedor">
        <p>
          OpenClockIn · AGPL-3.0 · Software libre de Ixaya · Sin un PSC contratado no se emite
          constancia de tiempo.
        </p>
      </div>
    </footer>
  </div>
</template>
