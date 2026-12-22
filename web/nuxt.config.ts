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

  // La dirección del API de fichaje (PHP) se lee en el servidor de `OPENCLOCKIN_API_PHP`:
  // sin ella la interfaz no inventa un estado, dice que no puede leer el del servidor.

  // El código del centro del demo lo pone el despliegue, no la interfaz: la portada enlaza al
  // terminal de ese centro. Se fija al compilar con `OPENCLOCKIN_DEMO_CENTRO`, y en caliente con
  // `NUXT_PUBLIC_DEMO_CENTRO`.
  runtimeConfig: {
    public: {
      demoCentro: process.env.OPENCLOCKIN_DEMO_CENTRO ?? 'DEMO-01',

      // AGPL-3.0 §13: quien usa este servicio por red tiene que poder pedir el código que
      // corre. El valor de origen es el repositorio público; quien instala apunta a SU copia
      // con `NUXT_PUBLIC_SOURCE_URL` sin recompilar. La clave tiene que estar declarada aquí:
      // Nuxt sólo reapunta las claves declaradas, y sin ella el enlace se sirve sin `href`.
      sourceUrl: 'https://github.com/Ixaya/openclockin'
    }
  },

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
          content: 'Demo pública de un reloj checador con sellos de prueba'
        }
      ],
      link: [{ rel: 'icon', href: '/marca/ixaya.svg', type: 'image/svg+xml' }]
    }
  },

  nitro: {
    // Sin caché en ninguna pantalla ni en el API: el estado es del momento.
    // La portada no redirige: `/` sirve la misma pantalla de fichaje (alias en `pages/fichar.vue`)
    // para que la banda de demo esté en el HTML de la URL que se comparte.
    routeRules: {
      '/fichar': { headers: { 'cache-control': 'no-store' } },
      '/t/**': { headers: { 'cache-control': 'no-store' } },
      // El portal administrativo enseña el día de hoy: tampoco se guarda.
      '/admin/**': { headers: { 'cache-control': 'no-store' } },
      '/api/**': { headers: { 'cache-control': 'no-store' } }
    }
  },

  typescript: { strict: true }
})
