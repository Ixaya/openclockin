/**
 * A dónde se puede volver después de entrar.
 *
 * El destino viaja en la URL (`/entrar?destino=/admin`), así que es entrada de cualquiera:
 * aceptarlo tal cual convertiría el formulario de entrada en un redirector abierto. La lista
 * es corta a propósito — las superficies de este sitio y nada más.
 */
const DESTINOS = [/^\/admin$/, /^\/admin\/turnos$/, /^\/admin\/informe$/, /^\/mis-marcas$/, /^\/fichar$/]

export function destinoPermitido(valor: unknown, porDefecto = '/fichar'): string {
  return typeof valor === 'string' && DESTINOS.some((patron) => patron.test(valor)) ? valor : porDefecto
}
