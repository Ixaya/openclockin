/**
 * El estado del fichaje para una pantalla.
 *
 * En el servidor se usa el que ya pidió el middleware (`estado-php.ts`), que es donde se
 * puede reenviar al navegador la cookie del API; en el navegador se pide a `/api/estado`,
 * que hace la misma petición. Nunca se fabrica un estado: si el API falla, la pantalla
 * recibe el problema y lo enseña.
 *
 * Las dos ramas devuelven **la misma forma** (`{ estado }` o `{ error }`). La ruta
 * `/api/estado` contesta el estado tal cual, sin envolverlo, así que aquí se envuelve: las
 * pantallas leen `'estado' in resultado` y, con una forma distinta en el navegador, el
 * formulario llegaba con el `_csrf` vacío en cuanto se navegaba por un enlace — el portal y
 * el fichaje sólo funcionaban recargando la página entera.
 */
import type { EstadoApi, ProblemaApi, ResultadoEstado } from '~~/server/utils/contrato'
import type { ConsultaEstado } from '~~/server/utils/estado'

export function useEstadoPhp(clave: string, consulta: ConsultaEstado = {}) {
  return useAsyncData<ResultadoEstado>(clave, () => {
    if (import.meta.server) {
      const preparado = useRequestEvent()?.context.estadoPhp as ResultadoEstado | undefined
      return Promise.resolve(
        preparado ?? { error: { codigo: 0, mensaje: 'el estado del fichaje no se pidió a tiempo' } }
      )
    }

    return $fetch<EstadoApi | { error: ProblemaApi }>('/api/estado', {
      query: {
        centro: consulta.centro,
        marca: consulta.marca,
        duplicada: consulta.duplicada ? '1' : undefined
      },
      ignoreResponseError: true
    })
      .then((cuerpo): ResultadoEstado =>
        'error' in cuerpo ? { error: cuerpo.error } : { estado: cuerpo }
      )
      .catch(
        (causa: Error): ResultadoEstado => ({
          error: { codigo: 0, mensaje: `no se pudo leer el estado del fichaje: ${causa.message}` }
        })
      )
  })
}

/** Separa lo que devolvió el API en estado o problema, sin rellenar huecos. */
export function partir(resultado: Ref<ResultadoEstado | null | undefined>) {
  const estado = computed(() => (resultado.value && 'estado' in resultado.value ? resultado.value.estado : null))
  const problema = computed(() => (resultado.value && 'error' in resultado.value ? resultado.value.error : null))
  return { estado, problema }
}
