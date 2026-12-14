# Verificación de la interfaz de fichaje

Todo lo de aquí está medido sobre la compilación de esta rama (`npm run build`) servida
con `node .output/server/index.mjs`, no sobre el servidor de desarrollo. Fecha de la
medición: 13-dic-2026.

Cómo reproducirlo:

```bash
npm install && npm run build
node --test tests/                 # criterios 3, 5 y estados del sello
PORT=3100 OPENCLOCKIN_PERMITIR_OPS=1 node .output/server/index.mjs
# y las capturas con Chrome por CDP, ver más abajo
```

## Criterio 1 · Capturas a 360 y 1440 del «turno en curso» y del «recién fichado»

| Estado | 360 px | 1440 px |
|---|---|---|
| Turno en curso | `docs/capturas/turno-en-curso-360.png` | `docs/capturas/turno-en-curso-1440.png` |
| Recién fichado (sellada) | `docs/capturas/recien-fichado-360.png` | `docs/capturas/recien-fichado-1440.png` |

De propina, las otras tres pantallas: `mis-marcas-360.png`, `terminal-pin-360.png` y
`en-cola-de-sellado-360.png`.

Capturadas con Chrome headless por CDP, `Emulation.setDeviceMetricsOverride` a 360×740 y
1440×900 y `Emulation.setDeviceMetricsOverride` de 1× de densidad (el PNG mide
exactamente 360×740 y 1440×900). Sin desborde horizontal en ninguna:

```
fichar turno en curso   scrollWidth 345 = clientWidth 345   (360)
fichar turno en curso   scrollWidth 1440 = clientWidth 1440 (1440)
```

A 360 el botón queda **visible sin desplazar** (medido: `top 586`, `bottom 694` en un
viewport de 740, alto 108 px) porque en móvil se ancla al borde inferior mientras se lee
el estado del turno.

## Criterio 2 · Contraste medido, ninguno por debajo de 4,5:1

Se mide el **DOM servido**, no la tabla de tokens: para cada nodo con texto se toma su
color computado y el primer fondo opaco de sus ancestros (con mezcla alfa), y se calcula
la razón WCAG 2.1 con sRGB linealizado.

**80 pares medidos en 7 pantallas · 0 por debajo del mínimo · peor caso 5,80:1.**

| Par | Texto | Fondo | Razón | Mínimo |
|---|---|---|---|---|
| Texto secundario sobre marfil | `#556069` | `#f5f3ee` | **5,80** | 4,5 |
| Texto secundario sobre papel | `#556069` | `#fdfcf9` | 6,27 | 4,5 |
| Tinta sobre marfil | `#121b24` | `#f5f3ee` | 15,68 | 4,5 |
| Tinta sobre papel | `#121b24` | `#fdfcf9` | 16,94 | 4,5 |
| Azul de marca sobre papel («Sellada», enlaces) | `#2e4e6a` | `#fdfcf9` | 8,48 | 4,5 |
| Azul de marca sobre marfil («En curso») | `#2e4e6a` | `#f5f3ee` | 7,84 | 4,5 |
| Papel sobre azul de marca (botón de fichar) | `#fdfcf9` | `#2e4e6a` | 8,48 | 4,5 |
| Atención sobre su tinte («En cola de sellado») | `#7a4a00` | `#f3eee5` | 6,47 | 4,5 |
| Texto secundario sobre el tinte de atención | `#556069` | `#f3eee5` | 5,80 | 4,5 |
| Anillo de foco sobre el papel (fondo **detrás** del anillo) | `#345f90` | `#fdfcf9` | 6,43 | 3,0 |

Los dos únicos valores que no son un token de `tokens.css` son el tinte de atención
(`#f3eee5` = `#7a4a00` al 8 % sobre `#fdfcf9`, declarado en el comentario de
`app/assets/css/app.css`) y nada más: no entra ningún color nuevo a la paleta.

## Criterio 3 · Fichaje completo con el teclado, sin ratón, en una pasada

Eventos de tecla reales por CDP (`Input.dispatchKeyEvent`, `Tab` y `Enter`), no
`element.click()` ni `focus()` por script. Secuencia registrada leyendo
`document.activeElement` en cada paso:

```
/entrar    Tab 1 → a.saltar            «Saltar al contenido»
           Tab 2 → a.marca             «OpenClockIn»
           Tab 3 → a                   «Fichar»
           Tab 4 → a                   «Mis marcas»
           Tab 5 → a                   «Entrar»
           Tab 6 → select#trabajador   «Ana Belén Ruiz»
           Tab 7 → button              «Entrar a fichar»
           Enter  → 303 /fichar

/fichar    Tab 1 → a.saltar            «Saltar al contenido»
           Enter → main#principal      (el foco entra al contenido)
           Tab 2 → button              «Fichar salida»
           Enter → 303 /fichar?marca=… «Salida registrada»
```

Y la prueba de que **no hace falta JavaScript**: el HTML servido lleva
`<form method="post" action="/fichar">` con sus campos ocultos y el botón es un
`<button type="submit">`; el test falla si aparece cualquier `onclick`.

## Criterio 4 · Con el sellado caído, la confirmación dice «en cola de sellado»

Captura: `docs/capturas/en-cola-de-sellado-360.png`. Con
`POST /__dev/sellado activo=0` (simula el PSC sin responder):

```
sello: En cola de sellado
detalle: La marca está guardada, pero todavía no hay constancia: se sellará cuando el PSC
         responda. La hora registrada es la del servidor y no cambia.
¿aparece la palabra «Sellada»?: False
```

Aserciones del test: contiene «En cola de sellado» y «todavía no hay constancia», **no**
contiene `>Sellada<` y **no** contiene «listo» en ninguna forma.

## Criterio 5 · El botón no dispara dos veces con doble clic

Dos POST seguidos con el mismo `_idem` (el token que pinta el formulario) y la misma
cookie de sesión:

```
POST 1 → 303 /fichar?marca=0a901d72-9909-42d4-8e66-45744fd28e3c
POST 2 → 303 /fichar?marca=0a901d72-9909-42d4-8e66-45744fd28e3c&duplicada=1
marcas del periodo: antes=1 después=2
```

La segunda respuesta apunta **a la misma marca** y la confirmación avisa: «Esta marca ya
estaba registrada hace un momento: no se creó otra». Hay un segundo cinturón: dos POST con
tokens de idempotencia **distintos** y el mismo tipo dentro de 60 s también devuelven la
misma marca (test aparte).

## Accesibilidad, además

- `lang="es-MX"` en las siete pantallas medidas; un solo `h1` por pantalla.
- Zona táctil: todos los controles ≥ 44×44 px salvo dos enlaces **en prosa**
  (`Volver a fichar`, `Ver mis marcas del periodo`, 20 y 16 px de alto), exentos por
  WCAG 2.2 SC 2.5.8 al ser enlaces dentro de una frase.
- Foco visible: `3px solid #345f90` con `outline-offset: 3px`; el anillo cae sobre el
  papel (6,43:1), no sobre el relleno del botón.
- Tras fichar, el foco aterriza en el `h1` de la confirmación (`tabindex="-1"` +
  `autofocus`), así que un lector de pantalla anuncia el resultado al instante.
- Sin JavaScript el tiempo acumulado es el de la carga y la propia pantalla lo dice
  (`<noscript>`). Con JavaScript avanza cada segundo midiendo **una vez** el desfase con
  el reloj del dispositivo: la hora sigue siendo la del servidor.

## Lo que esta entrega NO demuestra

- **No hay sello real**: el adaptador genera un folio de referencia y no se ha contratado
  ningún PSC. La interfaz lo dice en la confirmación. Sin PSC no hay constancia válida.
- **No hay base de datos**: el estado vive en memoria de un proceso.
- **No hay QR impreso**: el enlace del terminal se publica en pantalla; la imagen QR no la
  genera esta entrega.
- **Solo se ha medido en Chromium** (el navegador del banco de pruebas). Firefox y Safari
  quedan sin verificar.
