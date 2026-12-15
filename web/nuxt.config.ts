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

  // AGPL §13: quien usa este servicio por red tiene que poder pedir el código que corre.
  // La URL se lee del entorno (`NUXT_PUBLIC_SOURCE_URL`) y no se cuece en el build: quien
  // instala apunta a su propia copia, con sus cambios, sin recompilar la interfaz.
  runtimeConfig: {
    public: {
      sourceUrl: 'https://pm.ixaya.com/plugins/git/ixaya/openclockin'
    }
  },

  // La dirección del API de fichaje (PHP) se lee en el servidor de `OPENCLOCKIN_API_PHP`:
  // sin ella la interfaz no inventa un estado, dice que no puede leer el del servidor.

  app: {
    head: {
      htmlAttrs: { lang: 'es-MX' },
      meta: [
        { charset: 'utf-8' },
        { name: 'viewport', content: 'width=device-width, initial-scale=1' },
        { name: 'theme-color', content: '#2e4e6a' },
        { name: 'robots', content: 'noindex, nofollow' },
        {
          name: 'description',
          content: 'Reloj checador con libro append-only y sellado de tiempo (RFC 3161) por un PSC acreditado.'
        }
      ],
      link: [{ rel: 'icon', href: '/marca/ixaya.svg', type: 'image/svg+xml' }]
    }
  },

  nitro: {
    // Sin caché en ninguna pantalla ni en el API: el estado es del momento.
    routeRules: {
      '/': { redirect: { to: '/fichar', statusCode: 302 } },
      '/fichar': { headers: { 'cache-control': 'no-store' } },
      '/t/**': { headers: { 'cache-control': 'no-store' } },
      '/api/**': { headers: { 'cache-control': 'no-store' } }
    }
  },

  typescript: { strict: true }
})
