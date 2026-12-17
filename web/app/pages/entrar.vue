<script setup lang="ts">
/**
 * Entrada al producto. Verifica el API: aquí sólo se pinta el formulario con el `_csrf` que
 * él emite y se envía. El API verifica la contraseña y emite la cookie; esta pantalla no
 * decide ninguna sesión.
 *
 * Dos cosas del demo público, y las dos son de la pantalla:
 *
 *  · **Las cuentas de demostración**, escritas aquí con su contraseña, para que el visitante
 *    entre en un clic sin abrir el repositorio. Se entra igual que cualquier otra cuenta: el
 *    rol y la sesión son de verdad, y lo que se ve depende de la cuenta.
 *  · **El destino**: si la puerta mandó aquí desde `/admin` o `/mis-marcas`, después de
 *    entrar se vuelve a esa pantalla y no al fichaje.
 */
import type { EstadoApi, ProblemaApi } from '~~/server/utils/contrato'
import type { CuentaDemo } from '~~/server/utils/demo-cuentas'

const ruta = useRoute()
const codigo = typeof ruta.query.error === 'string' ? ruta.query.error : ''
const motivo = typeof ruta.query.motivo === 'string' ? ruta.query.motivo : ''
const codigoApi = typeof ruta.query.api === 'string' ? ruta.query.api : ''
/** A dónde volver después de entrar. Lo valida el servidor al enviar el formulario. */
const destino = typeof ruta.query.destino === 'string' ? ruta.query.destino : ''

/**
 * A dónde lleva cada cuenta de demostración: la de administración, al panel; la de la
 * persona, a su portal. Cada superficie es un sistema distinto y quien entra por una cuenta
 * de prueba tiene que caer en el suyo: sin esto las dos caían en el fichaje y la de
 * administración rebotaba a `/entrar?motivo=sesion` diciendo que la sesión se había
 * terminado cuando se acababa de abrir.
 *
 * Si la puerta trajo un destino (`/entrar?destino=/admin/turnos`), se respeta **cuando esa
 * cuenta puede abrirlo**: entrar desde una pantalla y aterrizar en otra es justo lo que la
 * puerta evita.
 */
const destinoDeCuenta = (cuenta: CuentaDemo) => {
  const administra = cuenta.rol === 'administración'
  const suyo = administra ? '/admin' : '/mis-marcas'
  if (!destino) return suyo
  const puedeAbrirlo = administra ? destino.startsWith('/admin') : ['/mis-marcas', '/fichar'].includes(destino)
  return puedeAbrirlo ? destino : suyo
}

const { data: resultado } = await useEstadoPhp('entrar')
const estado = computed<EstadoApi | null>(() =>
  resultado.value && 'estado' in resultado.value ? resultado.value.estado : null
)
const problema = computed<ProblemaApi | null>(() =>
  resultado.value && 'error' in resultado.value ? resultado.value.error : null
)

/**
 * Las cuentas del demo y su contraseña, del servidor: la clave se lee del entorno en cada
 * petición, así que la pantalla no repite un valor compilado. Si no se puede leer, la
 * pantalla sigue sirviendo para entrar a mano.
 */
interface EntradaDemo {
  clave: string
  cuentas: CuentaDemo[]
}

const { data: demo } = await useAsyncData<EntradaDemo | null>('demo-cuentas', async () => {
  try {
    return await $fetch<EntradaDemo>('/api/demo', { ignoreResponseError: true })
  } catch {
    return null
  }
})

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
        <input v-if="destino" type="hidden" name="destino" :value="destino" />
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

      <section v-if="demo && demo.cuentas.length > 0" class="mt-6" aria-labelledby="titulo-cuentas-demo">
        <h2 id="titulo-cuentas-demo" class="rotulo">Entrar con las cuentas de demostración</h2>
        <p class="nota mt-2">
          Este demo es público y sus cuentas también: se entra en un clic con una de ellas, sin
          registro. La contraseña de las dos es <code class="mono">{{ demo.clave }}</code>. Cada
          cuenta ve lo suyo y nada más: la de trabajador sólo sus marcas, la de administración el
          panel del centro.
        </p>

        <!-- Un formulario por cuenta: sin JavaScript, un solo clic y con `_csrf` de verdad. -->
        <form
          v-for="cuenta in demo.cuentas"
          :key="cuenta.codigo"
          method="post"
          action="/entrar"
          class="mt-3"
        >
          <input type="hidden" name="_csrf" :value="estado?.formulario?.csrf ?? ''" />
          <input type="hidden" name="codigo" :value="cuenta.codigo" />
          <input type="hidden" name="contrasena" :value="demo.clave" />
          <input type="hidden" name="destino" :value="destinoDeCuenta(cuenta)" />
          <button type="submit" class="boton-secundario boton-secundario--ancho">
            <span class="boton-secundario__texto">
              Entrar como {{ cuenta.rol }} · <code class="mono">{{ cuenta.codigo }}</code>
            </span>
            <span class="boton-secundario__sub">{{ cuenta.para }}</span>
          </button>
        </form>
      </section>

      <p class="nota mt-5">
        Cada terminal del centro tiene su propio enlace (<code class="mono">/t/&lt;código del
        centro&gt;</code>); lo entrega quien administre el centro de trabajo.
      </p>
    </div>
  </main>
</template>
