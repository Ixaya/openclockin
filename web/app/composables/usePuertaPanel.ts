/**
 * La puerta del panel cuando la navegación la hace el navegador.
 *
 * `server/middleware/puerta.ts` corta en el servidor: pide el portal con la cookie de quien
 * mira y, sin sesión, contesta `303` a `/entrar?destino=<ruta>`. Pero esa capa sólo se ejecuta
 * si hay una petición de `/admin`, y en la navegación de cliente no la hay: Nuxt pinta la
 * página y es ella la que pide `/api/admin/portal`, que contesta `401`. Sin esto, el recorrido
 * desde la portada acababa en una pantalla «HTTP 401» sin formularios y sin salida, mientras
 * que la misma URL recargada sí daba la puerta.
 * La regla es la misma que la del servidor, y por eso el destino es el mismo: el `path` de la
 * pantalla —lo único que acepta la lista corta de `server/utils/destino.ts`—, no el `fullPath`
 * con su consulta, que la puerta descartaría.
 *
 * No esconde nada: el 401 lo sigue decidiendo el API con la cookie de quien mira. Aquí sólo se
 * traduce, como en el servidor.
 */
import type { ProblemaApi } from '~~/server/utils/contrato'

export function usePuertaPanel() {
  const ruta = useRoute()

  /** El formulario de entrada con la vuelta a esta pantalla. */
  const aEntrar = computed(() => `/entrar?destino=${encodeURI(ruta.path)}`)

  /**
   * Sin sesión, a la puerta. Devuelve `true` si se ha mandado, para que la pantalla no pinte
   * el problema como si fuera el final del camino.
   *
   * Un problema que no sea `401` (el API caído, un `403` de rol) **no** se convierte en una
   * entrada: ahí no hay ninguna sesión que abrir, y la pantalla lo dice con su enlace.
   */
  async function sinSesionALaPuerta(problema: ProblemaApi | null): Promise<boolean> {
    if (!problema || problema.codigo !== 401) return false
    await navigateTo(aEntrar.value, { redirectCode: 303, replace: true })
    return true
  }

  return { aEntrar, sinSesionALaPuerta }
}
