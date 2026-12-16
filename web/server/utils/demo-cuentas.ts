/**
 * Las cuentas de demostración, a la vista en la pantalla de entrada.
 *
 * Un demo que obliga a abrir el repositorio para encontrar la contraseña se recorre mal: se
 * entregan la cuenta de administración y la de una persona de prueba, con su clave, para que
 * `/entrar` las escriba tal cual. **No es un atajo de autenticación**: se entra por
 * `POST /entrar`, el API verifica la contraseña y emite su cookie, y cada superficie comprueba
 * sesión y rol. Lo único público es la contraseña, y lo es a propósito: está en
 * `docs/DEMO.md` desde la primera pieza del demo.
 *
 * La clave se lee del entorno en cada petición (`claveDemo()`), no de un valor compilado: si
 * el despliegue cambia `OPENCLOCKIN_DEMO_PASSWORD`, la pantalla lo dice al día siguiente.
 */
/** La cuenta de administración la siembra `bin/seed-demo` sin persona enlazada. */
export const CUENTA_ADMIN_DEMO = 'admin-demo'

/** La persona de prueba que enseña el portal del empleado. */
export const CUENTA_TRABAJADOR_DEMO = 'EMP-001'

export interface CuentaDemo {
  /** El código de acceso. */
  codigo: string
  /** Qué superficie abre: lo que el visitante necesita saber antes de pulsar. */
  rol: 'administración' | 'trabajador'
  /** Qué va a ver dentro. */
  para: string
}

export const CUENTAS_DEMO: CuentaDemo[] = [
  {
    codigo: CUENTA_ADMIN_DEMO,
    rol: 'administración',
    para: 'el panel: quién está fichado hoy, los turnos del día y el informe del periodo'
  },
  {
    codigo: CUENTA_TRABAJADOR_DEMO,
    rol: 'trabajador',
    para: 'su portal: sólo sus marcas, con su huella y el estado de su sello'
  }
]
