<script setup lang="ts">
/**
 * Portada del demo: la entrada de los tres sistemas, no una página de producto.
 *
 * Quien llega tiene que saber en un renglón qué es cada superficie y cuál le toca, sin
 * jerga: el kiosko es el aparato de la pared del centro, el portal del empleado es donde
 * cada persona ve sus propias marcas y el panel es de quien administra el centro. La
 * navegación del sitio no lleva a ningún sitio nuevo: se elige aquí.
 *
 * No pide credenciales ni consulta el API: si el API está caído, esta página sigue diciendo
 * qué hay y a dónde ir. Los tres enlaces son `GET` y funcionan sin JavaScript; el código del
 * centro del demo lo pone el despliegue (`OPENCLOCKIN_DEMO_CENTRO`), no esta página.
 */
const centroDemo = useRuntimeConfig().public.demoCentro as string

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

useHead({ title: 'Demo pública · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div class="portada">
      <p class="rotulo">Demo pública · tres sistemas</p>
      <h1 class="mt-1">Por dónde entrar</h1>

      <ul class="entradas mt-3">
        <li v-for="sistema in sistemas" :key="sistema.id">
          <NuxtLink :to="sistema.ruta" class="entrada">
            <span class="entrada__nombre">{{ sistema.nombre }}</span>
            <span class="entrada__para">{{ sistema.para }}</span>
            <span class="entrada__boton">{{ sistema.boton }}</span>
          </NuxtLink>
        </li>
      </ul>

      <p class="nota mt-3">
        Los tres funcionan sin JavaScript y sin registro: las cuentas del demo se escriben en la
        pantalla de entrada. El panel pide sesión de administración; el portal, la de la persona.
      </p>

      <p class="nota mt-2">
        Las marcas que veas dicen «Sello de pruebas»: no las emite un prestador de servicios de
        certificación acreditado, así que no son una constancia NOM-151.
      </p>
    </div>
  </main>
</template>
