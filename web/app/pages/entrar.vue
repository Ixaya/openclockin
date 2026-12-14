<script setup lang="ts">
/**
 * Acceso de demostración: la v1 no tiene gestión de usuarios todavía. En
 * producción la sesión la emite el backend con el rol real del trabajador.
 */
interface Acceso {
  trabajadores: { id: string; nombre: string }[]
  csrf: string
}

const traer = useRequestFetch()
const { data } = await useAsyncData('acceso', () => traer<Acceso>('/api/acceso'))

const MENSAJES: Record<string, string> = {
  csrf: 'El formulario caducó antes de enviarse.',
  trabajador: 'No se reconoció al trabajador.',
  sesion: 'Tu sesión terminó. Vuelve a entrar.'
}
const ruta = useRoute()
const codigo = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const mensaje = codigo ? (MENSAJES[codigo] ?? 'No se pudo entrar.') : ''

useHead({ title: 'Entrar · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div class="pagina-corta">
      <h1>Entrar</h1>
      <p class="nota mt-2">
        Selección de trabajador de demostración. La versión de producción usa el acceso real del
        centro de trabajo.
      </p>

      <p v-if="mensaje" class="aviso" role="alert"><strong>No se entró.</strong> {{ mensaje }}</p>

      <form method="post" action="/entrar" class="mt-5">
        <input type="hidden" name="_csrf" :value="data?.csrf ?? ''" />
        <div class="campo">
          <label for="trabajador">Trabajador</label>
          <select id="trabajador" name="trabajador" required>
            <option v-for="t in data?.trabajadores ?? []" :key="t.id" :value="t.id">
              {{ t.nombre }}
            </option>
          </select>
        </div>
        <button type="submit" class="boton-secundario boton-secundario--ancho mt-4">
          <span class="boton-secundario__texto">Entrar a fichar</span>
        </button>
      </form>

      <p class="nota mt-5">
        ¿Terminal del centro? El enlace fijo no pide sesión: pide PIN o tarjeta en
        <a href="/t/sucursal-centro">/t/sucursal-centro</a>.
      </p>
    </div>
  </main>
</template>
