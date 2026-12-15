<script setup lang="ts">
/**
 * Cascarón de la aplicación. En el terminal fijo no hay navegación: el
 * trabajador no debe poder irse a otra pantalla desde el aparato del centro.
 */
const ruta = useRoute()
const esTerminal = computed(() => ruta.path.startsWith('/t/'))

/**
 * AGPL §13: el servicio en red tiene que ofrecer el código que corre. La URL la pone quien
 * instala (`NUXT_PUBLIC_SOURCE_URL`); si no la pone, apunta al repositorio de origen.
 */
const { sourceUrl } = useRuntimeConfig().public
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
        <p class="pie__fuente">
          <a :href="sourceUrl" rel="noopener noreferrer">Código fuente de esta versión</a>
          <span class="pie__nota">(AGPL-3.0 §13: puedes pedirlo y modificarlo)</span>
        </p>
      </div>
    </footer>
  </div>
</template>
