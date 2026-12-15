/**
 * El estado del fichaje para una pantalla.
 *
 * En el servidor se usa el que ya pidió el middleware (`estado-php.ts`), que es donde se
 * puede reenviar al navegador la cookie del API; en el navegador se pide a `/api/estado`,
 * que hace la misma petición. Nunca se fabrica un estado: si el API falla, la pantalla
 * recibe el problema y lo enseña.
 */
import type { ResultadoEstado } from '~~/server/utils/contrato'
import type { ConsultaEstado } from '~~/server/utils/estado'

export function useEstadoPhp(clave: string, consulta: ConsultaEstado = {}) {
  return useAsyncData<ResultadoEstado>(clave, () => {
    if (import.meta.server) {
      const preparado = useRequestEvent()?.context.estadoPhp as ResultadoEstado | undefined
      return Promise.resolve(
        preparado ?? { error: { codigo: 0, mensaje: 'el estado del fichaje no se pidió a tiempo' } }
      )
    }

    return $fetch<ResultadoEstado>('/api/estado', {
      query: {
        centro: consulta.centro,
        marca: consulta.marca,
        duplicada: consulta.duplicada ? '1' : undefined
      },
      ignoreResponseError: true
    })
  })
}

/** Separa lo que devolvió el API en estado o problema, sin rellenar huecos. */
export function partir(resultado: Ref<ResultadoEstado | null | undefined>) {
  const estado = computed(() => (resultado.value && 'estado' in resultado.value ? resultado.value.estado : null))
  const problema = computed(() => (resultado.value && 'error' in resultado.value ? resultado.value.error : null))
  return { estado, problema }
}
