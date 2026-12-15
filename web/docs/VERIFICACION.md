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
OPENCLOCKIN_PHP=$(command -v php) npm test      # 31 pruebas, 0 fallos
```

Cada ejecución de la suite crea una base desechable, la migra con `bin/migrate up`, siembra
el primer administrador con `bin/seed-admin`, da de alta el centro y las personas **por las
rutas `/admin/*` del propio API**, y sólo entonces arranca la interfaz contra ese API. Al
terminar, borra la base. No hay dobles: las 31 pruebas hablan HTTP con lo mismo que se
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
| Recién fichado (en cola de sellado) | `docs/capturas/recien-fichado-360.png` | `docs/capturas/recien-fichado-1440.png` |

De propina: `mis-marcas-360.png`, `terminal-pin-360.png` y `en-cola-de-sellado-360.png`.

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
| `#7a4a00` | `#f3eee5` | 6,47 | 4,5 | confirmación («En cola de sellado») |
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

## Criterio 4 · Sin sello, la confirmación dice «en cola de sellado»

El API devuelve hoy `sellado.activo = false` e `intentos = 0` en toda marca, porque no hay
transporte al PSC. Captura: `docs/capturas/en-cola-de-sellado-360.png`.

```
sello: En cola de sellado
detalle: La marca está guardada, pero todavía no hay constancia: se sellará cuando el PSC
         responda. La hora registrada es la del servidor y no cambia.
Intentos de sellado: 0.
¿aparece la palabra «Sellada»?: False
¿aparece «listo»?: False
```

Aserciones de la prueba: contiene «En cola de sellado» y «todavía no hay constancia», **no**
contiene `>Sellada<` y **no** contiene «listo» en ninguna forma. La palabra «Sellada» sólo
se pinta con `estado = 'sellada'`, que sin PSC no ocurre nunca.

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
se emite constancia de tiempo»), la nota de la confirmación y la metadescripción («Reloj
checador con libro append-only y sellado de tiempo (RFC 3161) por un PSC acreditado»).

## Criterio 7 · Cero datos de personas verosímiles

El HTML servido de las cuatro pantallas no contiene nombres plausibles ni correos (prueba
propia), y las capturas se hicieron con las identidades de prueba que siembra el arnés:
**`EMP-001 · Trabajadora de Prueba`** y `EMP-002 · Trabajador de Prueba`, en el centro
`CDMX-01 · Sucursal Centro`. Ni «Ana Belén Ruiz» ni «Omar Cano» existen ya en el código.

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
- **No hay sello real**: no hay PSC contratado, así que no hay estado `sellada` que enseñar.
- **Sólo se ha medido en Chromium** (el navegador del banco de pruebas). Firefox y Safari
  quedan sin verificar.
- **Tras fichar, el foco queda en el documento, no en el `h1`** de la confirmación: el
  `autofocus` no lo aplica el navegador en una navegación SSR. El `h1` conserva
  `tabindex="-1"` para poder llevarlo ahí; gestionarlo con JavaScript es una mejora de
  accesibilidad pendiente, medida y anotada, no un arreglo escondido en esta entrega.
- **No hay QR impreso**: el enlace del terminal se publica en pantalla; la imagen QR no la
  genera esta entrega.
