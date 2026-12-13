/**
 * La hora del servidor va en cada respuesta. No es decoración: es la prueba de
 * que lo que se pinta en la confirmación viene del servidor y no del teléfono.
 */
export default defineEventHandler((event) => {
  setHeader(event, 'x-hora-del-servidor', new Date().toISOString())
})
