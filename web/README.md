# OpenClockIn — interfaz de fichaje

La parte que el trabajador usa dos veces al día: un botón grande que dice **qué va a
hacer antes de hacerlo**, el estado del turno, y una confirmación que no miente sobre
el sello.

- **Pila**: Nuxt 4 (Vue 3 + Vite + Nitro). No es capricho: el criterio de la v1 exige
  que el botón de fichaje funcione **sin JavaScript** (formulario `POST` con
  confirmación servida), y eso obliga a renderizar en el servidor. Nuxt es la pila Vue
  de la casa más SSR, con una sola base de código.
- **Marca**: los tokens son una **copia byte a byte** del fichero de tokens de
  ixaya.org (`app/assets/css/tokens.css`, `sha256 e4890b7f…`). Aquí no se declara
  ningún color nuevo; el único valor fuera de token es un tinte declarado del color de
  atención (`#f3eee5` = `#7a4a00` al 8 % sobre `#fdfcf9`).
- **Adaptador de referencia**: el servidor Nitro guarda el estado en memoria. Sirve
  para recorrer y probar la interfaz de punta a punta; el libro append-only real es
  PostgreSQL y lo construye `backend-dev` (`feat/punch-ledger`). El contrato que la
  interfaz consume está en [`docs/API-CONTRACT.md`](docs/API-CONTRACT.md).

## Cómo se levanta

```bash
npm install
npm run build
npm test          # integración contra el servidor compilado
OPENCLOCKIN_PERMITIR_OPS=1 npm start
```

Con `OPENCLOCKIN_PERMITIR_OPS=1` se habilita `POST /__dev/sellado` (`activo=0|1`), que
simula el PSC caído para poder ver y capturar la confirmación «en cola de sellado».
Sin esa variable la ruta no existe (404).

Variables:

| Variable | Por defecto | Para qué |
|---|---|---|
| `PORT` | `3000` | puerto del servidor |
| `OPENCLOCKIN_SECRETO` | aleatorio por arranque | firma de la cookie de sesión y del token CSRF. Si cambia, las sesiones y los formularios abiertos dejan de valer |
| `OPENCLOCKIN_PERMITIR_OPS` | — | `1` expone el interruptor de sellado para pruebas |
| `NUXT_ZONA_HORARIA` | `America/Mexico_City` | zona con la que se muestran las horas (la hora que decide es UTC del servidor) |

## Rutas

| Ruta | Qué es |
|---|---|
| `/fichar` | pantalla de fichaje: estado del turno + botón principal + marcas secundarias |
| `/fichar?marca=<id>` | confirmación de la marca: hora del servidor y estado del sello |
| `/mis-marcas` | marcas del periodo con las correcciones y su motivo |
| `/t/<centro>` | terminal fija: identificación por PIN o tarjeta, sin sesión permanente |
| `/entrar` | selector de trabajador **de demostración** (la v1 no tiene gestión de usuarios) |

## Decisiones que se ven en el código

- **La hora es del servidor.** Se guarda en UTC y se pinta en la zona del centro. Con
  JavaScript el tiempo acumulado avanza midiendo **una vez** el desfase con el reloj del
  dispositivo: un móvil con la hora mal puesta no mueve nada.
- **Doble envío**: el formulario lleva un `_idem` (token de idempotencia) y el servidor
  lo usa como clave; además hay una ventana de 60 s por trabajador y tipo de marca. Dos
  POST seguidos devuelven **la misma marca** y la confirmación avisa de que ya estaba.
- **El sello no se adorna**: «Sellada» sólo si el PSC contestó; si no, «en cola de
  sellado» con el texto de que todavía no hay constancia. Nunca se dice «listo».
- **Terminal sin sesión**: la identificación del aparato caduca a los 2 minutos y una
  sesión web abierta en el mismo navegador **no** vale en el terminal.

## Límites conocidos

- El adaptador guarda en memoria de un proceso: se pierde al reiniciar y no sirve para
  varias instancias. Es a propósito, para no inventar la capa de datos que es de
  `backend-dev`.
- `POST /entrar` es un selector de demostración, no autenticación de producto.
- La identificación por tarjeta se resuelve con un lector de teclado (escribe el UID y
  pulsa Enter), que es como funcionan los lectores de banda en las terminales físicas.
- El enlace del terminal se puede imprimir como QR, pero **la imagen QR no la genera
  esta entrega**: el enlace está publicado en la pantalla (`/t/<centro>`).
