import type { TipoMarca, TramoTrabajo } from './dominio'

export interface Accion {
  tipo: TipoMarca
  /** Texto del botón: lo que dice el botón antes de pulsarlo. */
  etiqueta: string
  /** Qué se va a hacer, en una frase: «Vas a fichar <que>». */
  que: string
  detalle: string
  principal: boolean
}

/** Qué se puede hacer ahora, y con qué palabras se anuncia ANTES de hacerlo. */
export function acciones(estadoTurno: TramoTrabajo | null): { principal: Accion; secundarias: Accion[] } {
  if (!estadoTurno) {
    return {
      principal: {
        tipo: 'entrada',
        etiqueta: 'Fichar entrada',
        que: 'la entrada',
        detalle: 'Abre el turno con la hora del servidor.',
        principal: true
      },
      secundarias: []
    }
  }
  if (estadoTurno.enComida) {
    return {
      principal: {
        tipo: 'comida_fin',
        etiqueta: 'Terminar comida',
        que: 'la vuelta de comida',
        detalle: 'Reanuda el turno; el tiempo de comida no se cuenta.',
        principal: true
      },
      secundarias: [
        {
          tipo: 'salida',
          etiqueta: 'Fichar salida',
          que: 'la salida',
          detalle: 'Cierra el turno ahora.',
          principal: false
        }
      ]
    }
  }
  if (estadoTurno.enPausa) {
    return {
      principal: {
        tipo: 'pausa_fin',
        etiqueta: 'Reanudar turno',
        que: 'la vuelta de la pausa',
        detalle: 'Termina la pausa y sigue contando el tiempo.',
        principal: true
      },
      secundarias: [
        {
          tipo: 'salida',
          etiqueta: 'Fichar salida',
          que: 'la salida',
          detalle: 'Cierra el turno ahora.',
          principal: false
        }
      ]
    }
  }
  return {
    principal: {
      tipo: 'salida',
      etiqueta: 'Fichar salida',
      que: 'la salida',
      detalle: 'Cierra el turno abierto y calcula la jornada.',
      principal: true
    },
    secundarias: [
      {
        tipo: 'comida_inicio',
        etiqueta: 'Salir a comer',
        que: 'la salida a comer',
        detalle: 'Detiene el cómputo hasta que vuelvas.',
        principal: false
      },
      {
        tipo: 'pausa_inicio',
        etiqueta: 'Tomar pausa',
        que: 'el inicio de la pausa',
        detalle: 'Detiene el cómputo hasta que vuelvas.',
        principal: false
      }
    ]
  }
}
