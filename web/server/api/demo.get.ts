/**
 * Las cuentas de demostración y su contraseña, para la pantalla de entrada.
 *
 * Es lo único que `/entrar` necesita del servidor: la clave se lee del entorno en cada
 * petición (nunca de un valor compilado), y las cuentas son las que siembra `bin/seed-demo`.
 * Entrar sigue siendo entrar: `POST /entrar` y la cookie del API.
 */
import { claveDemo } from '../utils/demo'
import { CUENTAS_DEMO } from '../utils/demo-cuentas'

export default defineEventHandler(() => ({
  clave: claveDemo(),
  cuentas: CUENTAS_DEMO
}))
