<script setup lang="ts">
/**
 * Portada del demo público.
 *
 * Existe por dos razones concretas: la URL que se comparte tiene que contestar 200 a quien
 * llegue sin sesión, y el recorrido de dos minutos tiene que empezar en algún sitio. No pide
 * credenciales ni consulta el API: si el API está caído, esta página sigue diciendo qué es
 * esto y a dónde ir.
 *
 * El enlace del terminal sale de `OPENCLOCKIN_DEMO_CENTRO` (por defecto `DEMO-01`): el código
 * del centro es del despliegue, no de la interfaz. Aquí no hay contraseñas escritas.
 */
const centroDemo = useRuntimeConfig().public.demoCentro as string

useHead({ title: 'Demo pública · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div class="pagina-corta">
      <p class="rotulo">Demo pública</p>
      <h1 class="mt-1">OpenClockIn</h1>
      <p class="mt-3">
        Un reloj checador con libro append-only: cada marca se guarda con su huella y su sello de
        tiempo. En este demo los sellos son de pruebas y los datos se reinician cada día.
      </p>

      <NuxtLink :to="`/t/${centroDemo}`" class="boton-fichar mt-5">
        <span class="boton-fichar__texto">Abrir el terminal</span>
        <span class="boton-fichar__sub">
          Elige una de las seis personas de prueba y ficha en dos toques, sin PIN.
        </span>
      </NuxtLink>

      <p class="nota mt-5">
        Las marcas que veas dicen «Sello de pruebas»: no las emite un prestador de servicios de
        certificación acreditado, así que no son una constancia NOM-151.
      </p>

      <p class="nota mt-3">
        La otra superficie es la web: <NuxtLink to="/entrar">entrar con una cuenta de prueba</NuxtLink>.
        Las cuentas (<code class="mono">EMP-001</code>…<code class="mono">EMP-006</code>) y su
        contraseña pública están en <code class="mono">docs/DEMO.md</code> del repositorio.
      </p>

      <p class="nota mt-3">
        Y la de quien administra:
        <NuxtLink to="/admin">panel administrativo</NuxtLink> — quién está fichado hoy, los turnos
        del día y las horas por persona y periodo.
      </p>
    </div>
  </main>
</template>
