/**
 * Reloj en vivo sobre la hora del SERVIDOR.
 *
 * El primer render —servidor e hidratación— usa exactamente el instante que
 * mandó el servidor. Sólo después de montar se calcula el desfase con el reloj
 * del dispositivo y se avanza desde ahí: el desfase se mide una vez, así que un
 * móvil con la hora mal puesta no mueve la marca ni el tiempo acumulado.
 */
import { onMounted, onUnmounted, ref } from 'vue'

export function useReloj(ahoraUtc: string) {
  const referencia = Date.parse(ahoraUtc)
  const ahoraMs = ref(referencia)
  let temporizador: ReturnType<typeof setInterval> | undefined

  onMounted(() => {
    const desfase = referencia - Date.now()
    const paso = (): void => {
      ahoraMs.value = Date.now() + desfase
    }
    paso()
    temporizador = setInterval(paso, 1000)
  })

  onUnmounted(() => {
    if (temporizador) clearInterval(temporizador)
  })

  return { referencia, ahoraMs }
}
