/**
 * Piezas de servidor de la entrada rápida del demo.
 *
 * El demo no tiene autenticación de producto: las cuentas `EMP-001…EMP-006` son públicas a
 * propósito (`docs/DEMO.md`) y comparten una contraseña que también es pública. Esta capa no
 * guarda identidad ninguna: abre la sesión en el **API** con `POST /entrar`, y lo único que
 * deja en el navegador es una marca de pantalla (`oci_demo_terminal`) que no identifica a
 * nadie por sí sola.
 *
 * Cuando el API sirva `POST /t/<centro>/identificar` (t_b73fab0d) todo esto se borra.
 */
import { deleteCookie, getCookie, setCookie, type H3Event } from 'h3'

/**
 * La contraseña pública del demo, la misma que usa `bin/seed-demo` por defecto. Está escrita
 * aquí a la vista porque es pública por diseño: no protege nada y está en `docs/DEMO.md`. Se
 * cambia con `OPENCLOCKIN_DEMO_PASSWORD`, igual que en la semilla.
 */
const CLAVE_POR_DEFECTO = 'demo-publica'

/** Marca de pantalla: «esta pestaña entró por la lista del demo». No es una credencial. */
export const COOKIE_DEMO = 'oci_demo_terminal'

/** Los códigos que ofrece la lista del demo. Cerrado a propósito: es el demo, no un alta. */
const CODIGOS_DE_DEMO = /^EMP-00[1-6]$/

/** La entrada de demostración se puede apagar con `OPENCLOCKIN_DEMO=0`. */
export function demoEncendido(): boolean {
  return (process.env.OPENCLOCKIN_DEMO ?? '1').trim() !== '0'
}

export function claveDemo(): string {
  const puesta = (process.env.OPENCLOCKIN_DEMO_PASSWORD ?? '').trim()
  return puesta === '' ? CLAVE_POR_DEFECTO : puesta
}

export function esCodigoDeDemo(valor: string): boolean {
  return CODIGOS_DE_DEMO.test(valor)
}

/**
 * Deja la marca de pantalla. Sin `HttpOnly` a propósito: la página tiene que poder leerla al
 * pintar en el navegador para enseñar lo mismo que sirvió el servidor. Escribirla a mano no
 * identifica a nadie —la identidad es la sesión del API—, así que no hay nada que proteger ahí.
 */
export function marcarDemo(event: H3Event, codigo: string): void {
  setCookie(event, COOKIE_DEMO, codigo, {
    httpOnly: false,
    sameSite: 'lax',
    path: '/',
    maxAge: 60 * 60 * 4
  })
}

export function olvidarDemo(event: H3Event): void {
  deleteCookie(event, COOKIE_DEMO, { path: '/' })
}

export function codigoDemoEnPantalla(event: H3Event): string | null {
  return getCookie(event, COOKIE_DEMO) ?? null
}
