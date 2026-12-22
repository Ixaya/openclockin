<script setup lang="ts">
/**
 * Portada del demo: qué es OpenClockIn, el recorrido de dos minutos y la entrada a los tres
 * sistemas. No es una página de producto: es la que explica qué va a ver quien entra y lo
 * reparte entre el kiosko del centro, el portal del empleado y el panel de administración.
 *
 * Sin promesas que el software no cumpla: el libro es append-only y el sello viaja con cada
 * marca, pero en el demo el sello es de prueba y así se dice en la cabecera del producto y en
 * el pie. Nada de «cumple NOM-151».
 *
 * No pide credenciales ni consulta el API: si el API está caído, esta página sigue diciendo
 * qué hay y a dónde ir. Los tres enlaces son `GET` y funcionan sin JavaScript; el código del
 * centro del demo lo pone el despliegue (`OPENCLOCKIN_DEMO_CENTRO`), no esta página.
 */
const centroDemo = useRuntimeConfig().public.demoCentro as string
const sourceUrl = useRuntimeConfig().public.sourceUrl as string

const sistemas = computed(() => [
  {
    id: 'kiosko',
    nombre: 'Kiosko del centro',
    para: 'El aparato que está en la pared del centro: se identifica con PIN o tarjeta y ficha.',
    boton: 'Abrir el kiosko',
    ruta: `/t/${centroDemo}`
  },
  {
    id: 'portal',
    nombre: 'Portal del empleado',
    para: 'Cada persona entra con su cuenta y ve cómo va su turno; su historial queda a un clic.',
    boton: 'Entrar a fichar',
    ruta: '/entrar'
  },
  {
    id: 'panel',
    nombre: 'Panel administrativo',
    para: 'Quién está fichado hoy, los turnos del día y el informe de horas del periodo.',
    boton: 'Abrir el panel',
    ruta: '/admin'
  }
])

/** Qué mirar en cada uno de los tres sistemas: una línea por sistema, sin adjetivos. */
const miradas = [
  {
    id: 'kiosko',
    nombre: 'Kiosko del centro',
    que: 'la marca y su recibo, en una pantalla que funciona sin JavaScript.'
  },
  {
    id: 'portal',
    nombre: 'Portal del empleado',
    que: 'cómo va el turno de una persona y su historial, detrás de un enlace.'
  },
  {
    id: 'panel',
    nombre: 'Administración',
    que: 'quién está fichado hoy, los turnos del día y el informe con su descarga.'
  }
]

/** El recorrido, en cuatro pasos: fichar → recibo → panel → informe. */
const recorrido = [
  'Abre el kiosko y toca uno de los nombres de la lista de prueba: fichas sin PIN y ves el recibo de la marca.',
  'En el recibo mira la hora del servidor, la huella SHA-256, el id del recibo y el estado del sello: «Sello de pruebas».',
  'Entra al panel con la cuenta de administración: quién está fichado hoy y los turnos del día.',
  'Cierra en el informe de horas del periodo y descarga el CSV.'
]

useHead({ title: 'Demo pública · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div class="portada">
      <p class="rotulo">Demo pública · tres sistemas</p>
      <h1 class="mt-1">OpenClockIn, en dos minutos</h1>
      <p class="portada__entradilla">
        Un reloj checador con libro append-only y sellos de tiempo: cada marca se encadena con la
        anterior y no se puede editar ni borrar.
      </p>

      <section class="portada__seccion" aria-labelledby="titulo-entrar">
        <h2 id="titulo-entrar">Por dónde entrar</h2>

        <ul class="entradas mt-3">
          <li v-for="sistema in sistemas" :key="sistema.id" class="entrada">
            <h3 class="entrada__nombre">{{ sistema.nombre }}</h3>
            <p class="entrada__para">{{ sistema.para }}</p>
            <NuxtLink :to="sistema.ruta" class="entrada__boton">{{ sistema.boton }}</NuxtLink>
          </li>
        </ul>

        <p class="nota mt-3">
          Los tres funcionan sin JavaScript y sin registro: las cuentas del demo se escriben en la
          pantalla de entrada. El panel pide sesión de administración; el portal, la de la persona.
        </p>
      </section>

      <section class="portada__seccion" aria-labelledby="titulo-que-es">
        <h2 id="titulo-que-es">Qué es</h2>
        <p class="portada__texto">
          El libro de marcas es la única fuente de verdad: quién fichó, a qué hora del servidor y
          desde qué aparato. El sello de tiempo viaja con cada marca; en este demo es un sello de
          prueba, así que no acredita nada por sí solo.
        </p>
      </section>

      <section class="portada__seccion" aria-labelledby="titulo-recorrido">
        <h2 id="titulo-recorrido">Recorrido de dos minutos</h2>
        <ol class="portada__pasos">
          <li v-for="paso in recorrido" :key="paso">{{ paso }}</li>
        </ol>
      </section>

      <section class="portada__seccion" aria-labelledby="titulo-mirar">
        <h2 id="titulo-mirar">Qué mirar en cada sistema</h2>
        <ul class="portada__miradas">
          <li v-for="mirada in miradas" :key="mirada.id">
            <strong>{{ mirada.nombre }}:</strong> {{ mirada.que }}
          </li>
        </ul>
      </section>

      <p class="nota portada__licencia">
        Código y licencia: OpenClockIn es software libre con licencia AGPL-3.0 (§13), así que
        puedes pedir y modificar el código que sirve esta demo.
        <a :href="sourceUrl" rel="noopener noreferrer">Código fuente de esta versión</a>.
      </p>
    </div>
  </main>
</template>
