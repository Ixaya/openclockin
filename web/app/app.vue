<script setup lang="ts">
/**
 * Cascarón del demo. Tiene TRES capas y no pueden compartir identidad visual:
 *
 *  1. **Marco de Ixaya** (arriba): una franja fina que dice de quién es el proyecto y enlaza a
 *     ixaya.org. Es la única parte con la marca de Ixaya.
 *  2. **Separador**: una línea de 2 px a todo lo ancho con su etiqueta («Aquí empieza el
 *     producto»), para que el límite se vea y no se adivine.
 *  3. **Producto** (debajo): su propia cabecera, con el nombre del sistema en el que está quien
 *     mira y el aviso de demo, y sin la marca de Ixaya dentro.
 *
 * Por qué importa: en producción el producto es marca blanca (logo y colores por cliente). Un
 * demo que mezcla las dos marcas enseña un límite que el producto no tiene.
 *
 * El aviso de demo va en el HTML que sirve el servidor, dentro de la capa del producto: dice
 * qué es (datos sintéticos), qué pasa con los datos (se reinicia cada día) y qué es el sello
 * (de pruebas), sin prometer NOM-151.
 */
const ruta = useRoute()
const esKiosko = computed(() => ruta.path.startsWith('/t/'))
const esInicio = computed(() => ruta.path === '/')

/** El sistema de la superficie actual. La portada no es ninguno de los tres: los elige. */
const sistema = computed(() => {
  if (ruta.path.startsWith('/admin')) return 'Administración'
  if (ruta.path.startsWith('/t/')) return 'Kiosko del centro'
  if (['/entrar', '/fichar', '/mis-marcas'].includes(ruta.path)) return 'Portal del empleado'
  return ''
})

/**
 * AGPL §13: el servicio en red tiene que ofrecer el código que corre. La URL la pone quien
 * instala (`NUXT_PUBLIC_SOURCE_URL`); si no la pone, apunta al repositorio de origen. El tipo
 * de `runtimeConfig.public` llega como `unknown`, así que se declara aquí una vez.
 */
const sourceUrl = useRuntimeConfig().public.sourceUrl as string
</script>

<template>
  <div class="app">
    <a class="saltar" href="#principal">Saltar al contenido</a>

    <!-- Capa 1 · marco de Ixaya: franja fina, la única con la marca de Ixaya. -->
    <div class="marco">
      <div class="contenedor marco__fila">
        <p class="marco__texto">
          <a class="marco__enlace" href="https://ixaya.org" rel="noopener noreferrer">Ixaya.org</a>
          <span aria-hidden="true"> · </span>proyecto OpenClockIn — demo pública
        </p>
      </div>
    </div>

    <!-- Capa 2 · separador: etiqueta pequeña y línea de 2 px a todo lo ancho. -->
    <div class="separador">
      <div class="contenedor separador__fila">
        <p class="separador__etiqueta">Aquí empieza el producto</p>
      </div>
      <div class="separador__linea" role="presentation"></div>
    </div>

    <!-- Capa 3 · producto: cabecera propia (sistema + aviso de demo), sin marca de Ixaya. -->
    <header class="producto">
      <div class="contenedor producto__fila">
        <p class="producto__marca">OpenClockIn</p>

        <p v-if="sistema" class="sistema">
          <span class="oculto-visual">Sistema: </span>{{ sistema }}
        </p>

        <nav v-if="!esInicio && !esKiosko" class="producto__nav" aria-label="Principal">
          <NuxtLink to="/">Inicio</NuxtLink>
        </nav>
      </div>

      <div class="contenedor">
        <p class="producto__aviso">
          Demo pública · datos sintéticos · se reinicia cada día · sellos de prueba: no es una
          constancia NOM-151 ni tiene validez legal.
        </p>
      </div>
    </header>

    <NuxtPage />

    <footer v-if="!esKiosko" class="pie">
      <div class="contenedor">
        <p>OpenClockIn · AGPL-3.0 · Sin un PSC contratado no se emite constancia de tiempo.</p>
        <p class="mt-2">
          Toda marca de este demo sale como «Sello de pruebas»: no la emite un prestador de
          servicios de certificación acreditado.
        </p>
        <p class="mt-2">
          <a :href="sourceUrl" rel="noopener noreferrer">Código fuente de esta versión</a>
          <span class="pie__nota">(AGPL-3.0 §13: puedes pedirlo y modificarlo)</span>
        </p>
      </div>
    </footer>
  </div>
</template>
