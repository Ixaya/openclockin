<script setup lang="ts">
/**
 * Entrada a fichar. Verifica el API: aquí sólo se pinta el formulario con el `_csrf` que él
 * emite y se envía. No hay lista de personas que elegir —eso no es autenticación— ni
 * contraseñas de ejemplo en el código.
 */
import type { EstadoApi, ProblemaApi } from '~~/server/utils/contrato'

const ruta = useRoute()
const codigo = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const motivo = typeof ruta.query.motivo === 'string' ? ruta.query.motivo : ''
const codigoApi = typeof ruta.query.api === 'string' ? ruta.query.api : ''

const { data: resultado } = await useEstadoPhp('entrar')
const estado = computed<EstadoApi | null>(() =>
  resultado.value && 'estado' in resultado.value ? resultado.value.estado : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

if (estado.value?.trabajador && codigo === '') {
  await navigateTo('/fichar', { redirectCode: 302 })
}

const MENSAJES: Record<string, string> = {
  csrf: 'El formulario caducó antes de enviarse.',
  credenciales: 'El código o la contraseña no son correctos.',
  bloqueo: 'Demasiados intentos fallidos. Espera unos minutos antes de volver a probar.',
  inactiva: 'Esa cuenta o ese centro están dados de baja. Habla con quien administre el centro.',
  sesion: 'Tu sesión terminó. Vuelve a entrar.',
  motivo: 'Tu sesión terminó. Vuelve a entrar.'
}
const mensaje = codigo
  ? codigo === 'api'
    ? `El servidor de fichaje contestó ${codigoApi === '0' || codigoApi === '' ? 'sin respuesta' : `HTTP ${codigoApi}`}. No se ha entrado.`
    : (MENSAJES[codigo] ?? 'No se pudo entrar.')
  : motivo === 'sesion'
    ? MENSAJES.sesion
    : ''

useHead({ title: 'Entrar · OpenClockIn' })
</script>

<template>
  <main id="principal" tabindex="-1" class="pantalla">
    <div v-if="problema" class="pagina-corta">
      <ProblemaApi :problema="problema" />
    </div>

    <div v-else class="pagina-corta">
      <h1>Entrar</h1>
      <p class="nota mt-2">
        Entra con el código de acceso y la contraseña que te dio quien administra tu centro de
        trabajo.
      </p>

      <p v-if="mensaje" class="aviso" role="alert"><strong>No se entró.</strong> {{ mensaje }}</p>

      <form method="post" action="/entrar" class="mt-5">
        <input type="hidden" name="_csrf" :value="estado?.formulario?.csrf ?? ''" />
        <div class="campo">
          <label for="codigo">Código de acceso</label>
          <input
            id="codigo"
            name="codigo"
            type="text"
            autocomplete="username"
            autocapitalize="off"
            spellcheck="false"
            required
          />
        </div>
        <div class="campo mt-3">
          <label for="contrasena">Contraseña</label>
          <input
            id="contrasena"
            name="contrasena"
            type="password"
            autocomplete="current-password"
            required
          />
        </div>
        <button type="submit" class="boton-secundario boton-secundario--ancho mt-4">
          <span class="boton-secundario__texto">Entrar a fichar</span>
        </button>
      </form>

      <p class="nota mt-5">
        Cada terminal del centro tiene su propio enlace (<code class="mono">/t/&lt;código del
        centro&gt;</code>); lo entrega quien administre el centro de trabajo.
      </p>
    </div>
  </main>
</template>
