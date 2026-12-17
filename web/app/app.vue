<script setup lang="ts">
/**
 * Cascarón de la aplicación. Hay tres sistemas en la misma instalación y cada uno se
 * anuncia: la cabecera dice en cuál está quien mira, para que nadie confunda el panel
 * administrativo con el kiosko del centro.
 *
 * El rótulo sale de la ruta y no de un componente por página: así las seis pantallas dicen
 * lo mismo sin repetirlo seis veces y sin una dependencia nueva.
 *
 * En el kiosko (`/t/…`) no hay cabecera ni pie del sitio: el aparato de la pared no tiene
 * menús, y en su pantalla no existen «Panel» ni «Mis marcas». La banda de demo sí sigue,
 * porque es un aviso que no puede depender de JavaScript ni de llegar al pie.
 *
 * La banda va en el HTML que sirve el servidor, antes de la pantalla: dice las tres cosas
 * que no se pueden callar en un demo público —qué es (datos sintéticos), qué pasa con los
 * datos (se reinician cada día) y qué es el sello (de pruebas)— sin prometer NOM-151.
 */
const ruta = useRoute()
const esKiosko = computed(() => ruta.path.startsWith('/t/'))
const esInicio = computed(() => ruta.path === '/')

/** El sistema de la superficie actual. La portada no es ninguno de los tres: los elige. */
const sistema = computed(() => {
  if (ruta.path.startsWith('/admin')) return 'Administración'
  if (['/entrar', '/fichar', '/mis-marcas'].includes(ruta.path)) return 'Portal del empleado'
  return ''
})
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

    <header v-if="!esKiosko" class="barra">
      <div class="contenedor barra__fila">
        <NuxtLink to="/" class="marca">
          <img src="/marca/ixaya.svg" alt="" width="28" height="28" />
          <span>OpenClockIn</span>
        </NuxtLink>

        <p v-if="sistema" class="sistema">
          <span class="oculto-visual">Sistema: </span>{{ sistema }}
        </p>

        <nav v-if="!esInicio" class="barra__nav" aria-label="Principal">
          <NuxtLink to="/">Inicio</NuxtLink>
        </nav>
      </div>
    </header>

    <NuxtPage />

    <footer v-if="!esKiosko" class="pie">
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
