<script setup lang="ts">
/**
 * Cascarón de la aplicación. En el terminal fijo no hay navegación: el
 * trabajador no debe poder irse a otra pantalla desde el aparato del centro.
 *
 * La banda de demo va aquí, antes de la pantalla y en el HTML que sirve el servidor: es un
 * aviso que no puede depender de JavaScript ni de que alguien llegue al pie. Dice las tres
 * cosas que no se pueden callar en un demo público —qué es (datos sintéticos), qué pasa con
 * los datos (se reinician cada día) y qué es el sello (de pruebas)— sin prometer NOM-151.
 */
const ruta = useRoute()
const esTerminal = computed(() => ruta.path.startsWith('/t/'))
</script>

<template>
  <div class="app">
    <a class="saltar" href="#principal">Saltar al contenido</a>

    <div class="banda-demo">
      <div class="contenedor">
        <p class="banda-demo__texto">
          Demo pública · datos sintéticos · se reinicia cada día · sellos de prueba: no es una
          constancia NOM-151 ni tiene validez legal.
        </p>
      </div>
    </div>

    <header class="barra">
      <div class="contenedor barra__fila">
        <NuxtLink to="/fichar" class="marca">
          <img src="/marca/ixaya.svg" alt="" width="28" height="28" />
          <span>OpenClockIn</span>
        </NuxtLink>

        <nav v-if="!esTerminal" class="barra__nav" aria-label="Principal">
          <NuxtLink to="/fichar">Fichar</NuxtLink>
          <NuxtLink to="/mis-marcas">Mis marcas</NuxtLink>
          <NuxtLink to="/admin">Panel</NuxtLink>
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
        <p class="mt-2">
          Toda marca de este demo sale como «Sello de pruebas»: no la emite un prestador de
          servicios de certificación acreditado.
        </p>
      </div>
    </footer>
  </div>
</template>
