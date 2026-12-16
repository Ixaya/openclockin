/**
 * La descarga del informe en CSV.
 *
 * El CSV —con su formato declarado: UTF-8 con BOM, separador `;`, coma decimal y sus
 * cabeceras en español— lo compone el API. Aquí sólo se reenvía el fichero **con la sesión de
 * quien descarga**: el API comprueba el rol y contesta `401`/`403` si no le toca, igual que
 * en el resto del panel. Esta capa no tiene identidad propia ni recodifica los bytes.
 */
import { getQuery, setResponseHeader, setResponseStatus, type H3Event } from 'h3'
import { ApiPhpError, pedirPhpCrudo } from '../../utils/api-php'

export default defineEventHandler(async (event: H3Event) => {
  const q = getQuery(event)
  const parametros = new URLSearchParams()
  for (const clave of ['desde', 'hasta', 'periodo', 'centro', 'trabajador']) {
    const valor = q[clave]
    if (typeof valor === 'string' && valor !== '') parametros.set(clave, valor)
  }
  const cola = parametros.size > 0 ? `?${parametros.toString()}` : ''

  setResponseHeader(event, 'cache-control', 'no-store')

  try {
    const respuesta = await pedirPhpCrudo(event, `/informe.csv${cola}`)

    if (respuesta.estado !== 200) {
      setResponseStatus(event, respuesta.estado >= 400 ? respuesta.estado : 502)
      return 'No se pudo componer el CSV del informe.'
    }

    setResponseHeader(event, 'content-type', respuesta.tipo || 'text/csv; charset=UTF-8')
    if (respuesta.disposicion) {
      setResponseHeader(event, 'content-disposition', respuesta.disposicion)
    }

    // Los bytes tal cual: el BOM del principio es lo que hace que la hoja de cálculo en
    // español abra el fichero como UTF-8.
    return respuesta.bytes
  } catch (causa) {
    const fallo = causa as ApiPhpError
    setResponseStatus(event, 502)
    return `No se pudo componer el CSV del informe: ${fallo.message}`
  }
})
