# Verificación de la interfaz de fichaje

Todo lo de aquí está medido sobre la compilación de esta rama (`npm run build`) servida con
`node .output/server/index.mjs` **delante del API PHP real y su PostgreSQL**, no sobre el
servidor de desarrollo y no contra un adaptador en memoria. Fecha de la medición:
15-dic-2026.

Cómo reproducirlo (PHP y `psql` en el `PATH`, PostgreSQL escuchando):

```bash
cd web
npm install && npm run build
PGHOST=127.0.0.1 PGPORT=5432 PGUSER=tu_usuario \
OPENCLOCKIN_PHP=$(command -v php) npm test      # 41 pruebas, 0 fallos
```

Cada ejecución de la suite crea una base desechable, la migra con `bin/migrate up`, siembra
el primer administrador con `bin/seed-admin`, da de alta el centro y las personas **por las
rutas `/admin/*` del propio API**, y sólo entonces arranca la interfaz contra ese API. Al
terminar, borra la base. No hay dobles: las 41 pruebas hablan HTTP con lo mismo que se
instala.

## Criterio 0 · La interfaz ya no tiene estado propio

| Lo que la pantalla necesita | De dónde sale ahora |
|---|---|
| Hora, zona y día | `GET /api/estado` del API (`now()` de PostgreSQL), reenviada además en `x-hora-del-servidor` |
| Turno abierto y tiempo trabajado | El API, derivado del libro |
| Qué marca toca y con qué palabras | El API (`acciones`) |
| `_csrf` y `_idem` del formulario | El API (`formulario`) |
| Identidad y rol | La cookie de sesión del API (`oci_sesion`), que la interfaz reenvía sin tocar |
| Estado del sello | El API (`sellada` / `en_cola`) |
| Marcas del periodo | El API (`periodo`) |

Lo único que esta capa decide es a qué ruta de la interfaz se sigue la `Location` del API
(`/panel` → `/fichar`); esa traducción y la comprobación de forma del contrato se prueban en
`tests/contrato.test.mjs`. El adaptador en memoria (`Map`s, `new Date()`, CSRF propio, PIN
propio) se borró entero: no quedó al lado.

## Criterio 1 · Capturas a 360 y 1440 del «turno en curso» y del «recién fichado»

| Estado | 360 px | 1440 px |
|---|---|---|
| Turno en curso | `docs/capturas/turno-en-curso-360.png` | `docs/capturas/turno-en-curso-1440.png` |
| Recién fichado (con sello de pruebas) | `docs/capturas/recien-fichado-360.png` | `docs/capturas/recien-fichado-1440.png` |

De propina: `mis-marcas-360.png`, `terminal-demo-360.png` (el kiosko con la lista del demo),
`terminal-demo-identificada-360.png` y `sello-de-pruebas-360.png`.

Capturadas con Chrome headless por CDP, `Emulation.setDeviceMetricsOverride` a 360×740 y
1440×900 con densidad 1× (el PNG mide exactamente 360×740 y 1440×900). Sin desborde
horizontal en ninguna de las pantallas medidas:

```
/fichar turno en curso   scrollWidth 360  = clientWidth 360   (360)
/fichar turno en curso   scrollWidth 1440 = clientWidth 1440  (1440)
/fichar confirmación     scrollWidth 360  = clientWidth 360   (360)
/mis-marcas              scrollWidth 360  = clientWidth 360   (360)
/t/CDMX-01               scrollWidth 360  = clientWidth 360   (360)
```

A 360 el botón principal queda **visible sin desplazar**: en móvil se ancla al borde
inferior y el estado del turno se lee encima.

## Criterio 2 · Contraste medido sobre el DOM servido, ninguno por debajo de 4,5:1

Se mide el **DOM servido**, no la tabla de tokens: para cada nodo con texto se toma su color
computado y el primer fondo opaco de sus ancestros (con mezcla alfa), y se calcula la razón
WCAG 2.1 con sRGB linealizado.

**112 pares medidos en 5 pantallas · 0 por debajo del mínimo · peor caso 5,57:1.**

| Pantalla | Pares medidos | Fallos |
|---|---|---|
| `/fichar` (turno en curso) | 28 | 0 |
| `/fichar?marca=…` (confirmación) | 20 | 0 |
| `/mis-marcas` | 36 | 0 |
| `/t/CDMX-01` (terminal) | 15 | 0 |
| `/entrar` (sin sesión) | 13 | 0 |

| Texto | Fondo | Razón | Mínimo | Dónde |
|---|---|---|---|---|
| `#556069` | `#f3eee5` | **5,57** | 4,5 | confirmación (nota sobre el tinte de atención) |
| `#556069` | `#f5f3ee` | 5,80 | 4,5 | `/fichar` |
| `#556069` | `#fdfcf9` | 6,27 | 4,5 | las cinco pantallas |
| `#7a4a00` | `#f3eee5` | 6,47 | 4,5 | confirmación («Sello de pruebas») y banda de demo |
| `#7a4a00` | `#fdfcf9` | 7,29 | 4,5 | `/mis-marcas` |
| `#2e4e6a` | `#f5f3ee` | 7,84 | 4,5 | `/fichar` («En curso») |
| `#fdfcf9` | `#2e4e6a` | 8,48 | 3,0 | `/fichar` (botón de fichar) |
| `#2e4e6a` | `#fdfcf9` | 8,48 | 4,5 | `/fichar`, `/mis-marcas` (enlaces) |
| `#121b24` | `#f3eee5` | 15,04 | 4,5 | confirmación |
| `#f5f3ee` | `#121b24` | 15,68 | 4,5 | las cinco pantallas |
| `#121b24` | `#f5f3ee` | 15,68 | 4,5 | `/fichar` |
| `#121b24` | `#fdfcf9` | 16,94 | 4,5 | las cinco pantallas |

Los dos únicos valores que no son un token de `tokens.css` son el tinte de atención
(`#f3eee5` = `#7a4a00` al 8 % sobre `#fdfcf9`, declarado en el comentario de
`app/assets/css/app.css`) y nada más: no entra ningún color nuevo a la paleta.

## Criterio 3 · Fichaje completo con el teclado, sin ratón, en una pasada

Eventos de tecla reales por CDP (`Input.dispatchKeyEvent`), no `element.click()` ni
`focus()` por script. Secuencia registrada leyendo `document.activeElement` en cada paso:

```
/entrar    Tab 1 → a.saltar        «Saltar al contenido»
           Tab 2 → a.marca         «OpenClockIn»
           Tab 3 → a               «Fichar»
           Tab 4 → a               «Mis marcas»
           Tab 5 → a               «Entrar»
           Tab 6 → input#codigo
           Tab 7 → input#contrasena
           Tab 8 → button          «Entrar a fichar»
           Enter → 303 /fichar     (la sesión la emite el API)

/fichar    (foco en el documento)
           Tab 1 → a.saltar        «Saltar al contenido»
           Tab 2 → a.marca         «OpenClockIn»
           Tab 3 → a               «Fichar»
           Tab 4 → a               «Mis marcas»
           Tab 5 → a               «Entrar»
           Tab 6 → button          «Fichar entrada · Hora del servidor»
           Enter → 303 /fichar?marca=…   h1 «Entrada registrada»
```

Y la prueba de que **no hace falta JavaScript**: el HTML servido lleva
`<form method="post" action="/fichar">` con sus campos ocultos y el botón es un
`<button type="submit">`; la suite falla si aparece cualquier `onclick`.

## Criterio 4 · Sin PSC, el sello es «de pruebas» y nunca «Sellada»

El API devuelve `sellado.activo = false` e `intentos = 0` en toda marca, porque no hay PSC
contratado: cualquier token que exista viene del transporte de pruebas (la TSA local). La
pantalla lo dice con el texto literal y no promete nada más. Capturas:
`docs/capturas/sello-de-pruebas-360.png` y `docs/capturas/demo-kiosko-375-confirmacion.png`.

```
sello: Sello de pruebas: lo emitió el transporte de pruebas de OpenClockIn, no un prestador
       de servicios de certificación acreditado. Acredita que este registro existía en ese
       instante y no se alteró después; no es una constancia NOM-151.
Intentos de sellado: 0.
¿aparece la palabra «Sellada»?: False
¿aparece «listo»?: False
```

Aserciones de la prueba: contiene el texto literal completo (las dos frases), **no** contiene
`>Sellada<` y **no** contiene «listo» en ninguna forma. «Sellada» sólo se pinta con
`estado = 'sellada'` **y** `sellado.activo = true` (token de un PSC contratado); es la regla
que vive en `app/utils/sello.ts` y la usan la confirmación, el terminal y el recibo de
`/mis-marcas`.

## Criterio 5 · El botón no dispara dos veces con doble clic

Dos POST seguidos con el mismo `_idem` (el token que pinta el API) y la misma cookie:

```
POST 1 → 303 /fichar?marca=beaecb95-11f8-4af2-a0db-15f543686cb6
POST 2 → 303 /fichar?marca=beaecb95-11f8-4af2-a0db-15f543686cb6&duplicada=1
marcas del periodo: antes=1 después=2
```

La segunda respuesta apunta **a la misma marca** y la confirmación avisa: «Esta marca ya
estaba registrada hace un momento: no se creó otra». La garantía es del API —`UNIQUE
(worker_id, idem)` en `punch_idem`— y hay un segundo cinturón: dos POST con tokens
**distintos** y el mismo tipo dentro de 60 s también devuelven la misma marca (prueba
aparte).

## Criterio 6 · Ninguna frase prohibida de §6.2

Prueba `ninguna pantalla dice una frase prohibida de §6.2`, sobre el HTML servido de
`/entrar`, `/fichar`, `/mis-marcas` y `/t/CDMX-01`:

```
/cumple[^.<]{0,20}nom-?151|certificad[oa][^.<]{0,20}nom-?151|prueba plena|valor legal|
 valor probatorio|\bfirma\b|stps|imss|no se puede[n]? alterar/i   → 0 coincidencias
```

Las cadenas que sí se pintan son las propuestas por `compliance` (§3.2 de su auditoría): el
subtítulo del botón («Hora del servidor · se guarda ya»), el pie («Sin un PSC contratado no
se emite constancia de tiempo»), la nota de la confirmación, el texto literal del sello de
pruebas y la metadescripción del demo («Demo pública de un reloj checador con sellos de
prueba»).

## Criterio 7 · Cero datos de personas verosímiles

El HTML servido de las cuatro pantallas no contiene nombres plausibles ni correos (prueba
propia), y las capturas se hicieron con las identidades de prueba que siembra el arnés:
**`EMP-001 · Trabajadora de Prueba`** y `EMP-002 · Trabajador de Prueba`, en el centro
`CDMX-01 · Sucursal Centro`. Ni «Ana Belén Ruiz» ni «Omar Cano» existen ya en el código.

## Criterio 8 · El demo tiene cara de demo: aviso, sello de pruebas y kiosko de dos toques

La banda de aviso vive en el layout (`app/app.vue`), **antes del `<main>` y en el HTML que
sirve el servidor**, así que sale en las dos superficies y con JavaScript apagado:

```
Demo pública · datos sintéticos · se reinicia cada día · sellos de prueba: no es una
constancia NOM-151 ni tiene validez legal.
```

Medido sobre la compilación servida con el API y PostgreSQL vivos:

```
pantalla        sello de pruebas  frases prohibidas  correos  http
/                        1                0             0     200
/entrar                  1                0             0     200
/t/DEMO-01               1                0             0     200
metadescripción: «Demo pública de un reloj checador con sellos de prueba»
```

El «sello de pruebas» del contador sale del pie de página, que lleva la frase con el nombre
exacto; la etiqueta literal completa sale en la confirmación y en el recibo.

**Aviso y etiqueta visibles sin desplazar** (`getBoundingClientRect().bottom <= innerHeight`):

| Pantalla | 1440×900 | 375×667 |
|---|---|---|
| Banda de demo (portada) | bottom **47** | bottom **90** |
| Banda de demo (terminal) | bottom **47** | bottom **90** |
| Etiqueta del sello (terminal, confirmación) | bottom **638** | bottom **643** |
| Etiqueta del sello (`/fichar`, confirmación) | bottom **591** | bottom **657** |

**Sin desbordamiento horizontal a 375 px** (`document.documentElement.scrollWidth <= innerWidth`):
`/` → 375 = 375 · `/fichar` → 375 = 375 · `/t/DEMO-01` → 375 = 375 · `/mis-marcas` → 375 = 375.
A 1440 el ancho de documento es 1425 (la barra de desplazamiento), no desborda.

**Kiosko de dos toques, sin PIN**: `/t/<centro>` pinta arriba la lista corta del demo
(`EMP-001…EMP-006`, seis cuentas sintéticas). Toque 1 elige a la persona; toque 2 pulsa el
botón principal. Medido a 375: el botón de fichar mide **96 px de alto** con el texto a
**28,35 px** — lo más grande de la pantalla, por encima del título del centro (20 px) — y su
parte de abajo queda en 659 ≤ 667. El terminal de producto (PIN o tarjeta) sigue ahí, plegado
en un `<details>`: el demo no lo esconde, pero no deja que tape la entrada del demo.

**De dónde sale la identidad.** Esta capa no fabrica identidad: `POST /t/<centro>/demo/identificar`
pone el código elegido y la contraseña pública del demo en el `POST /entrar` **del API**, que
es quien abre la sesión. La cookie `oci_demo_terminal` sólo marca «esta pestaña entró por la
lista del demo» (sin `HttpOnly` para que el navegador pinte lo mismo que el servidor): no
identifica a nadie por sí sola, y una sesión web sin esa marca sigue sin pasar por
identificada en el terminal, como antes. `POST /t/<centro>/demo/fichar` es el `POST /fichar`
del API con el `centro` del enlace, y `POST /t/<centro>/demo/salir` cierra la sesión del API
y borra la marca (es lo que hace «Siguiente persona»).

Variables del despliegue:

| Variable | Por defecto | Qué hace |
|---|---|---|
| `OPENCLOCKIN_DEMO` | encendido | `0` apaga la entrada rápida del demo (las rutas contestan «está apagada»). |
| `OPENCLOCKIN_DEMO_PASSWORD` | `demo-publica` | La misma que usa `bin/seed-demo` para las cuentas de prueba. |
| `OPENCLOCKIN_DEMO_CENTRO` | `DEMO-01` | Centro al que enlaza la portada (en caliente: `NUXT_PUBLIC_DEMO_CENTRO`). |

Cuando el API sirva `POST /t/<centro>/identificar` y `/fichar` de verdad (`t_b73fab0d`), las
tres rutas `demo/*` se borran y el terminal vuelve a ser sólo PIN o tarjeta.

## Criterio 9 · Portal administrativo (`/admin`, `/admin/turnos`, `/admin/informe`)

Las tres pantallas de `DEMO-EN-LINEA-V1.md` §1. Todo lo que se cuenta aquí está medido sobre
la compilación de esta rama servida con `node .output/server/index.mjs` **delante del API PHP
real y su PostgreSQL**, con la semilla del demo (`bin/seed-demo`: centro `DEMO-01`, seis
personas `EMP-001…EMP-006`, 30 días de marcas) y un fichaje real de hoy.

El dato no lo pone la interfaz: las pantallas piden `/api/admin/portal` y `/api/admin/informe`,
que reenvían al API **con la cookie de quien mira** y devuelven lo que él contesta. La sesión y
el rol los decide el API (`401`/`403`); sin sesión, `/admin` y sus pantallas contestan `303` a
`/entrar?destino=…` y no se pinta la lista. `docs/HTTP-API.md` («Portal administrativo»)
declara esa forma.

### Capturas

| Pantalla | 375×667 | 1440×900 |
|---|---|---|
| `/admin` | `docs/capturas/admin-375.png` | `docs/capturas/admin-1440.png` |
| `/admin/turnos` | `docs/capturas/turnos-375.png` | `docs/capturas/turnos-1440.png` |
| `/admin/informe` (quincena en curso) | `docs/capturas/informe-375.png` | `docs/capturas/informe-1440.png` |
| `/admin/informe?desde=2026-12-14&hasta=2026-12-14` | `docs/capturas/informe-dia-375.png` | `docs/capturas/informe-dia-1440.png` |

Chrome headless por CDP, `Emulation.setDeviceMetricsOverride` a 375×667 y 1440×900 con
densidad 1×; los PNG miden exactamente eso (`375×667` y `1440×900`, comprobado leyendo la
cabecera IHDR).

### 375 px sin desbordamiento horizontal

`document.documentElement.scrollWidth` contra `window.innerWidth`, en la misma sesión de
navegador que produjo las capturas:

```
/admin                      scrollWidth 375  = innerWidth 375   ·  1440: 1425 <= 1440
/admin/turnos               scrollWidth 375  = innerWidth 375   ·  1440: 1425 <= 1440
/admin/informe              scrollWidth 375  = innerWidth 375   ·  1440: 1425 <= 1440
/admin/informe?desde&hasta  scrollWidth 375  = innerWidth 375   ·  1440: 1425 <= 1440
```

No hay tabla que empujar de lado: cada renglón es una rejilla de una columna a 375 px y de
tres a partir de 48rem.

### Contraste ≥ 4,5:1 medido sobre el DOM servido

Se recorre cada elemento con texto propio visible, se toma su `color` calculado y el fondo
efectivo (subiendo por los ancestros hasta uno opaco) y se calcula el cociente WCAG. Umbral
3:1 sólo para texto grande (≥24 px, o ≥18,66 px en negrita), 4,5:1 para el resto.

| Pantalla | 375 px | 1440 px | Peor cociente | Por debajo del umbral |
|---|---|---|---|---|
| `/admin` | 58 muestras | 58 | **5,80:1** | 0 |
| `/admin/turnos` | 73 muestras | 73 | **5,80:1** | 0 |
| `/admin/informe` | 433 muestras | 433 | **5,80:1** | 0 |
| `/admin/informe?desde&hasta` | 59 muestras | 59 | **5,80:1** | 0 |

5,80:1 es `--ix-color-text-muted` (#556069) sobre la tarjeta hundida (#f5f3ee): el par más
justo de la pantalla. Todos los tokens son los de `app/assets/css/tokens.css`; no se añadió ni
un color nuevo.

### El aviso de demo se ve sin desplazar

`getBoundingClientRect().bottom` de `.banda-demo` con la página arriba del todo: **90 px** a
375×667 y **47 px** a 1440×900, las dos veces dentro de la ventana. La banda la pinta el
layout (`app/app.vue`) y viaja en el HTML que sirve el servidor, no en JavaScript.

### El recorrido, cronometrado (6,29 s de los 120 s permitidos)

Medido en el navegador sobre esta misma pila, con la lista del demo:

| t (s) | Paso | Lo que se vio |
|---|---|---|
| 0,34 | abre `/t/DEMO-01` | la lista `EMP-001…EMP-006` |
| 1,54 | toca `EMP-002` | pantalla identificada, botón principal «Fichar entrada» |
| 3,05 | pulsa el botón | confirmación con **hora del servidor 19:50:33**, «Entrada registrada» y la huella `dd301a4911b1…a7403dc4` |
| 3,40 | abre `/admin/turnos` | `EMP-002 · En curso · Entrada 19:50 · Salida sin salida · En cola de sellado` |
| 3,75 | abre `/admin/informe` | el día del 14: `19:50 → sin salida · 0:00 · jornada incompleta` |
| 5,59 | vuelve y ficha la salida | `Salida registrada` a las 19:50:36 |
| 5,95 | `/admin/informe` | el día pasa a `19:50 → 19:50 · 0:00`, sin incidencia |
| 6,29 | `/admin/turnos` | `Turno cerrado · Entrada 19:50 · Salida 19:50`, las dos marcas en cola de sellado |

Total **6,29 s**, contando las cargas de página y los dos toques. Lo que sí depende del tiempo
real es la cifra de horas: un turno de tres segundos suma `0:00`, y el informe no la redondea
hacia arriba.

### Las horas suben cuando hay tiempo trabajado (turno de un minuto)

Mismo día, con `EMP-004` y esperando de verdad:

```
antes    el periodo (2026-12-14) no tenía fila de EMP-004 · total 0 min 02 s
entrada  19:52:30
salida   19:53:57
después  EMP-004 · 0:01 (0,02 h) · día 2026-12-14: 19:52 → 19:53 · 0:01 · total del periodo 1 min 28 s
```

El total del periodo sube de `0 min 02 s` a `1 min 28 s` porque hay 87 s trabajados, no porque
la pantalla los sume: los suma `Informe` en el API.

### Sin JavaScript las tres pantallas se leen

`Emulation.setScriptExecutionDisabled(true)` y recarga: `window.__NUXT__` no existe (nada
hidrató) y el texto del documento servido sigue estando entero — 1 453 caracteres en `/admin`,
1 381 en `/admin/turnos` y 5 334 en `/admin/informe`, con nombres, horas, estados de sello y la
navegación entre las tres secciones. El formulario del periodo es un `GET` normal y los enlaces
`NuxtLink` son `<a href>`: se puede pedir otro rango sin JavaScript.

### El fichaje sin JavaScript, recorrido entero con el ratón

Con el mismo `setScriptExecutionDisabled(true)` y clics de verdad (no `element.click()`):

```
/t/DEMO-01 con JS apagado    6 botones de la lista en el HTML servido
clic en EMP-005              pantalla identificada, «Fichar entrada»
clic en el botón principal   303 → /t/DEMO-01?marca=3f831ae3-…  ·  «Entrada registrada»
                             hora del servidor 19:58:21  ·  «Sello de pruebas: …»
/admin/turnos (JS apagado)   EMP-005 · En curso · Entrada 19:58 · Salida sin salida · En cola de sellado
/admin (JS apagado)          EMP-005 · En turno · Última marca: 19:58 entrada (hoy)
```

El recorrido completo de `DEMO-EN-LINEA-V1.md` §2 se cierra sin ejecutar una línea de
JavaScript, y la marca que se fichó así es la que el portal pinta después.

### Frases prohibidas y datos personales

`grep -Ei 'cumple NOM-151|certificado NOM-151|valor legal|prueba plena|firma electrónica
avanzada'` sobre el HTML servido de las tres pantallas → **0 coincidencias**; lo comprueba
también `tests/admin.test.mjs` en cada pasada. Cero correos y cero teléfonos: la lista sale de
la semilla (`EMP-00N · Trabajadora de Prueba 0N`).

### Lo que la suite cubre de estas pantallas

`tests/admin.test.mjs`, siete pruebas contra la instalación real (PostgreSQL + API PHP + esta
interfaz compilada):

1. `/admin` enseña a los trabajadores de la base, con su estado, sin correos, `noindex` y sin
   frases prohibidas.
2. Tras fichar de verdad, la marca aparece en `/admin/turnos` con su etiqueta y su estado de
   sello, y el panel dice «En turno».
3. El informe del día cuenta la entrada de hoy y declara la incidencia en vez de inventarse la
   jornada.
4. Un día con marcas conocidas (09:00→18:00) se lee como **9:00**, con entrada `09:00`, salida
   `18:00` y `9,00` horas. Las marcas de ese día entran por `Ledger::appendPunch`, no por un
   `INSERT` a mano.
5. El CSV del periodo se descarga con BOM, `;` y coma decimal.
6. Las tres pantallas traen los datos en el HTML servido (lo que las hace legibles sin JS).
7. Las frases prohibidas no aparecen en ninguna de las tres.

`npm test` en `web/`: **41 pruebas, 0 fallos**. La suite de PHP (`vendor/bin/phpunit`, con
`tests/PortalTest.php` y `tests/PortalHttpTest.php` añadidas): **276 pruebas, 1 426
aserciones, verde**.

## Accesibilidad, además (medido)

- `lang="es-MX"` y **un solo `h1`** en `/entrar`, `/fichar`, `/mis-marcas` y `/t/<centro>`.
- Foco visible real con teclado: `outline` `3px solid #345f90`, `outline-offset: 3px`, y
  `:focus-visible` activo al llegar con `Tab` (medido sobre el botón de fichar).
- Zonas táctiles: todos los controles superan **24×24 px** (WCAG 2.2 SC 2.5.8, AA). Sólo
  dos enlaces de la cabecera bajan de 44×44: «Saltar al contenido» (184×42) y la marca
  (154×28); el resto de controles mide 44 px o más de alto.
- Sin JavaScript el tiempo acumulado es el de la carga y la propia pantalla lo dice
  (`<noscript>`). Con JavaScript avanza cada segundo midiendo **una vez** el desfase con el
  reloj del dispositivo: la hora sigue siendo la del servidor.

## Lo que esta entrega NO demuestra

- **Terminal por PIN**: el contrato lo pide (`POST /t/<centro>/identificar` y
  `/t/<centro>/fichar`) y el API todavía no lo sirve. La pantalla reenvía el formulario y,
  al recibir `404`, dice que no hay identificación disponible; **no identifica a nadie**,
  porque esta capa no conoce PINs ni personas. Con una sesión web abierta en el mismo
  navegador tampoco: el API devuelve `modo: "web"` y la pantalla no lo confunde con una
  identificación del aparato. Hay prueba en los dos sentidos.
- **La entrada rápida del demo no es el terminal de producto**: abre la sesión de una cuenta
  de prueba con su contraseña pública (la de `docs/DEMO.md`), no con un PIN ni con una
  tarjeta, y la marca queda con `origen: web` porque es el `POST /fichar` del API el que la
  escribe. Es una pantalla de demostración declarada en pantalla, no autenticación.
- **No hay sello real**: no hay PSC contratado, así que no hay estado `sellada` que enseñar.
- **Sólo se ha medido en Chromium** (el navegador del banco de pruebas). Firefox y Safari
  quedan sin verificar.
- **Tras fichar, el foco queda en el documento, no en el `h1`** de la confirmación: el
  `autofocus` no lo aplica el navegador en una navegación SSR. El `h1` conserva
  `tabindex="-1"` para poder llevarlo ahí; gestionarlo con JavaScript es una mejora de
  accesibilidad pendiente, medida y anotada, no un arreglo escondido en esta entrega.
- **No hay QR impreso**: el enlace del terminal se publica en pantalla; la imagen QR no la
  genera esta entrega.
