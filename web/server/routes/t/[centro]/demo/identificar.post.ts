/**
 * Entrada rápida del demo: elige a la persona y la deja identificada en este terminal.
 *
 * No es una autenticación de producto y no la inventa esta capa: se apoya en el `POST /entrar`
 * del API con la cuenta pública del demo (`docs/DEMO.md`), que es la única identidad que el
 * producto sabe emitir hoy. El API es quien abre la sesión y quien decide si esa cuenta existe;
 * aquí sólo se pone el código elegido y la contraseña pública en su formulario.
 *
 * El día que el API sirva `POST /t/<centro>/identificar` (t_b73fab0d) esta ruta se borra.
 */
import { esRedireccion, formularioCrudo, pedirPhp, TIPO_FORMULARIO } from '../../../../utils/api-php'
import { claveDemo, demoEncendido, esCodigoDeDemo, marcarDemo } from '../../../../utils/demo'

export default defineEventHandler(async (event) => {
  const centro = String((event.context.params as Record<string, string>).centro ?? '')
  const volver = `/t/${encodeURIComponent(centro)}`

  if (!demoEncendido()) {
    return sendRedirect(event, `${volver}?error=demo-apagado`, 303)
  }

  const campos = new URLSearchParams(await formularioCrudo(event))
  const codigo = (campos.get('trabajador') ?? '').trim()
  if (!esCodigoDeDemo(codigo)) {
    return sendRedirect(event, `${volver}?error=demo-lista`, 303)
  }

  campos.set('codigo', codigo)
  campos.set('contrasena', claveDemo())

  try {
    const respuesta = await pedirPhp(event, '/entrar', {
      metodo: 'POST',
      cuerpo: campos.toString(),
      tipo: TIPO_FORMULARIO
    })

    if (!esRedireccion(respuesta.estado)) {
      return sendRedirect(event, `${volver}?error=api&api=${respuesta.estado}`, 303)
    }

    // El API contesta a `/panel` cuando abrió sesión y a `/entrar?error=…` cuando no. Cualquier
    // otra cosa no es una sesión abierta: no se marca la pantalla como identificada.
    const destino = new URL(respuesta.ubicacion ?? '', 'http://api.invalid')
    if (destino.pathname !== '/panel') {
      return sendRedirect(event, `${volver}?error=demo-acceso`, 303)
    }

    marcarDemo(event, codigo)
    return sendRedirect(event, volver, 303)
  } catch {
    return sendRedirect(event, `${volver}?error=api&api=0`, 303)
  }
})
