// OpenClockIn — interfaz de fichaje.
// SSR es requisito, no preferencia: el botón de fichaje tiene que funcionar sin
// JavaScript (formulario POST con confirmación servida), así que la app se
// renderiza en el servidor. Nuxt = Vue 3 + Vite + Nitro, la pila de la casa.
export default defineNuxtConfig({
  compatibilityDate: '2025-01-01',
  ssr: true,

  devtools: { enabled: false },
  telemetry: false,

  css: ['~/assets/css/tokens.css', '~/assets/css/app.css'],

  runtimeConfig: {
    // Zona del centro de trabajo: manda para mostrar horas. La hora que decide
    // es siempre la del servidor, en UTC.
    zonaHoraria: 'America/Mexico_City',
    // Interruptor de operación para simular el PSC caído (prueba de aceptación).
    // Sólo se expone por HTTP si OPENCLOCKIN_PERMITIR_OPS=1.
    sellado: 'activo'
  },

  app: {
    head: {
      htmlAttrs: { lang: 'es-MX' },
      meta: [
        { charset: 'utf-8' },
        { name: 'viewport', content: 'width=device-width, initial-scale=1' },
        { name: 'theme-color', content: '#2e4e6a' },
        { name: 'robots', content: 'noindex, nofollow' },
        { name: 'description', content: 'Reloj checador con constancias de conservación NOM-151.' }
      ],
      link: [{ rel: 'icon', href: '/marca/ixaya.svg', type: 'image/svg+xml' }]
    }
  },

  nitro: {
    // Estado de referencia en memoria: una sola instancia, un solo proceso.
    routeRules: {
      '/': { redirect: { to: '/fichar', statusCode: 302 } },
      '/fichar': { headers: { 'cache-control': 'no-store' } },
      '/t/**': { headers: { 'cache-control': 'no-store' } },
      '/api/**': { headers: { 'cache-control': 'no-store' } }
    }
  },

  typescript: { strict: true }
})
