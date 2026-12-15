/**
 * La lista corta del demo: las seis personas sintéticas que siembra `bin/seed-demo` en el
 * centro `DEMO-01`, con los nombres de `docs/DEMO.md`. Son datos inventados y se llaman así a
 * propósito: ningún nombre verosímil, ningún correo, ningún teléfono.
 *
 * Vive aquí y no en el servidor porque la pinta la pantalla del terminal; el servidor no la
 * necesita para nada: él reenvía el código elegido y el API decide si esa cuenta existe.
 */
export interface TrabajadorDemo {
  codigo: string
  nombre: string
}

export const TRABAJADORES_DEMO: TrabajadorDemo[] = [
  { codigo: 'EMP-001', nombre: 'Trabajadora de Prueba 01' },
  { codigo: 'EMP-002', nombre: 'Trabajadora de Prueba 02' },
  { codigo: 'EMP-003', nombre: 'Trabajadora de Prueba 03' },
  { codigo: 'EMP-004', nombre: 'Trabajadora de Prueba 04' },
  { codigo: 'EMP-005', nombre: 'Trabajadora de Prueba 05' },
  { codigo: 'EMP-006', nombre: 'Trabajadora de Prueba 06' }
]
