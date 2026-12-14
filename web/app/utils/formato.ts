/**
 * Formato de horas y duraciones. Se usa igual en el servidor y en el navegador:
 * el HTML servido y la hidratación producen exactamente la misma cadena.
 *
 * La hora que se muestra siempre sale de un instante UTC del servidor y se
 * pinta en la zona del centro de trabajo. La hora del dispositivo no decide.
 */
export function horaLocal(iso: string, zona: string): string {
  return new Intl.DateTimeFormat('es-MX', {
    timeZone: zona,
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23'
  }).format(new Date(iso))
}

export function horaLocalSeg(iso: string, zona: string): string {
  return new Intl.DateTimeFormat('es-MX', {
    timeZone: zona,
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
    hourCycle: 'h23'
  }).format(new Date(iso))
}

export function diaCorto(iso: string, zona: string): string {
  return new Intl.DateTimeFormat('es-MX', {
    timeZone: zona,
    weekday: 'short',
    day: 'numeric',
    month: 'short'
  }).format(new Date(iso))
}

export function diaLargo(iso: string, zona: string): string {
  return new Intl.DateTimeFormat('es-MX', {
    timeZone: zona,
    weekday: 'long',
    day: 'numeric',
    month: 'long',
    year: 'numeric'
  }).format(new Date(iso))
}

/** Kilometraje de reloj de pared en la zona, para agrupar por día. */
export function llaveDia(iso: string, zona: string): string {
  const partes = new Intl.DateTimeFormat('en-CA', {
    timeZone: zona,
    year: 'numeric',
    month: '2-digit',
    day: '2-digit'
  }).format(new Date(iso))
  return partes
}

/** «4 h 32 min» / «32 min 07 s»: legible de un vistazo, sin librerías. */
export function duracion(segundos: number): string {
  const total = Math.max(0, Math.round(segundos))
  const h = Math.floor(total / 3600)
  const m = Math.floor((total % 3600) / 60)
  const s = total % 60
  if (h > 0) return `${h} h ${String(m).padStart(2, '0')} min`
  return `${m} min ${String(s).padStart(2, '0')} s`
}

/** Huella abreviada para la pantalla; completa en el atributo title. */
export function huellaCorta(hash: string): string {
  return `${hash.slice(0, 12)}…${hash.slice(-8)}`
}
