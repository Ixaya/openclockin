# OpenClockIn — interfaz de fichaje

La parte que el trabajador usa dos veces al día: un botón grande que dice **qué va a hacer
antes de hacerlo**, el estado del turno, y una confirmación que no miente sobre el sello.

- **Pila**: Nuxt 4 (Vue 3 + Vite + Nitro). No es capricho: el criterio de la v1 exige que el
  botón de fichaje funcione **sin JavaScript** (formulario `POST` con confirmación servida),
  y eso obliga a renderizar en el servidor. Nuxt es la pila Vue de la casa más SSR, con una
  sola base de código.
- **Marca**: los tokens son una **copia byte a byte** del fichero de tokens de ixaya.org
  (`app/assets/css/tokens.css`, `sha256 e4890b7f…`). Aquí no se declara ningún color nuevo;
  el único valor fuera de token es un tinte declarado del color de atención (`#f3eee5` =
  `#7a4a00` al 8 % sobre `#fdfcf9`).
- **Dos procesos**: **PHP es el dueño del estado y de la sesión** (emite la cookie, pone la
  hora con `now()` de PostgreSQL y escribe en el libro). Esta interfaz **pinta y reenvía**:
  no guarda estado, no decide la hora y no habla con PostgreSQL. El contrato que consume está
  en [`docs/API-CONTRACT.md`](docs/API-CONTRACT.md).

## Cómo se levanta

Hacen falta los dos procesos: el API PHP con su PostgreSQL (ver `docs/HTTP-API.md` del repo)
y esta interfaz delante.

```bash
# 1 · el API (en la raíz del repo)
php bin/migrate up
OPENCLOCKIN_ADMIN_PASSWORD='…' php bin/seed-admin --code=admin
php -S 127.0.0.1:8080 -t public public/index.php

# 2 · la interfaz
cd web && npm install && npm run build
OPENCLOCKIN_API_PHP=http://127.0.0.1:8080 PORT=3000 node .output/server/index.mjs
```

Variables:

| Variable | Por defecto | Para qué |
|---|---|---|
| `PORT` | `3000` | puerto de la interfaz |
| `OPENCLOCKIN_API_PHP` | — (**obligatoria**) | dirección del API PHP. Sin ella la pantalla no inventa un estado: dice que no puede leerlo |
| `PGHOST` / `PGPORT` / `PGUSER` | `127.0.0.1` / `5432` / el usuario actual | sólo para `npm test`, que crea su propia base desechable |
| `OPENCLOCKIN_PHP` | `php` | binario de PHP que usa `npm test` |

## Pruebas

```bash
npm run build && npm test
```

`npm test` **no simula nada**: crea una base desechable, la migra, siembra el administrador,
da de alta el centro y las personas por las rutas `/admin/*` del API, arranca el API y esta
interfaz, y mide el HTML servido y las filas que PHP escribe. 31 pruebas, 0 fallos. Detalle y
mediciones en [`docs/VERIFICACION.md`](docs/VERIFICACION.md).

## Rutas

| Ruta | Qué es |
|---|---|
| `/fichar` | pantalla de fichaje: estado del turno + botón principal + marcas secundarias |
| `/fichar?marca=<id>` | confirmación de la marca: hora del servidor y estado del sello |
| `/mis-marcas` | marcas del periodo con las correcciones y su motivo |
| `/t/<centro>` | terminal fija del centro (identificación por PIN, pendiente en el API: ver límites) |
| `/entrar` | entrada con código de acceso y contraseña; la sesión la emite el API |
| `/admin` | portal administrativo: quién está fichado hoy y la hora de su última marca |
| `/admin/turnos` | turnos del día, marca a marca, con el estado de cada sello |
| `/admin/informe` | horas por persona y periodo, con sus días y sus incidencias; `?desde=&hasta=` |
| `/admin/informe.csv` | el mismo informe en CSV, reenviado desde el API |

## Decisiones que se ven en el código

- **La hora es del API.** Viaja en `x-hora-del-servidor` y en el estado; la interfaz la
  reenvía sin tocarla y la pinta en la zona del centro. Con JavaScript el tiempo acumulado
  avanza midiendo **una vez** el desfase con el reloj del dispositivo: un móvil con la hora
  mal puesta no mueve nada.
- **Doble envío**: el `_idem` y el `_csrf` los emite el API y la interfaz los reenvía; la
  idempotencia vive en `punch_idem`. Dos POST seguidos devuelven **la misma marca** y la
  confirmación avisa de que ya estaba.
- **El sello no se adorna**: «Sellada» sólo si el API dice `sellada`; si no, «en cola de
  sellado» con el texto de que todavía no hay constancia. Nunca se dice «listo», y el botón
  no promete el sello antes de pulsar.
- **Los errores del API se muestran**: si el estado no llega, la pantalla dice con qué
  código contestó y no pinta un fichaje vacío.

## Límites conocidos

- **El terminal por PIN no funciona todavía**: el API aún no sirve
  `POST /t/<centro>/identificar` ni `/t/<centro>/fichar`. La pantalla los reenvía y, al
  recibir `404`, lo dice; **no identifica a nadie**, porque esta capa no conoce PINs ni
  personas. Una sesión web abierta en el mismo navegador tampoco sirve como identificación
  del aparato (`modo` del API es `web`).
- **No hay sello real**: sin PSC contratado el API devuelve `sellado.activo = false`, así que
  el estado `sellada` no se ve nunca en esta instalación.
- La identificación por tarjeta se resolverá con un lector de teclado (escribe el UID y pulsa
  Enter), que es como funcionan los lectores de banda en las terminales físicas.
- El enlace del terminal se puede imprimir como QR, pero **la imagen QR no la genera esta
  entrega**: el enlace está publicado en la pantalla (`/t/<centro>`).
