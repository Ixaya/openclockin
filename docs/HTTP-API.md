# Capa HTTP de la v1 (piezas 1, 2, 3 y 8)

Lo que hoy sirve PHP: sesión, entrada y salida, alta de personas y centros, el fichaje
(`POST /fichar`, que escribe en el libro por `Ledger::appendPunch()`), la corrección de
marcas con autor y motivo (`POST /corregir-marca`) y el estado que pinta la pantalla
(`GET /api/estado`). El terminal por PIN, el sellado y los informes son de otras piezas;
esta capa deja el sitio donde encajan.

## Cómo se sirve

El documento raíz del servidor web es **`public/`**, y `src/`, `db/`, `tests/` y `vendor/`
quedan fuera de su alcance: ninguna URL adivinada sirve código.

```sh
composer install
export DATABASE_URL=postgres://usuario:clave@127.0.0.1:5432/openclockin
php bin/migrate up
OPENCLOCKIN_ADMIN_PASSWORD='…' php bin/seed-admin --code=admin@tucentro.mx

php -S 127.0.0.1:8080 -t public public/index.php      # desarrollo
```

En nginx basta con mandar todo lo que no sea un fichero existente a `index.php`; Apache,
con `FallbackResource /index.php` en el `DocumentRoot`.

`composer.json` pide `ext-pdo_pgsql`. Con una compilación estática de PHP el driver existe
(`PDO::getAvailableDrivers()` lo lista) pero `extension_loaded('pdo_pgsql')` devuelve falso,
así que `composer install` puede exigir `--ignore-platform-req=ext-pdo_pgsql`.

## Rutas

| Método | Ruta | Quién | Qué hace |
|---|---|---|---|
| `GET` | `/salud` | público | `{ok, ahora_utc, php}`. Sin sesión y sin tocar la base más que para la hora. |
| `GET` | `/entrar` | público | Formulario de entrada (`_csrf`, `codigo`, `contrasena`). |
| `POST` | `/entrar` | público | Verifica contraseña. `303` → `/panel`, o `303` → `/entrar?error=<motivo>`. |
| `POST` | `/salir` | sesión | Exige `_csrf`. Borra la sesión y la cookie. `303` → `/entrar`. |
| `GET` | `/fichar` | sesión | Página de fichaje sin JavaScript: turno abierto, botones y confirmación de la marca. |
| `POST` | `/fichar` | sesión | Ficha: `_csrf`, `_idem`, `tipo` y, opcional, `centro`. `303` → `/fichar?marca=<id>`. |
| `GET` | `/api/estado` | público (identidad si hay sesión) | Todo lo que pinta una pantalla, con el contrato de `web/docs/API-CONTRACT.md`. Admite `?marca=<id>` y `?centro=<code>`. |
| `GET` | `/panel` | sesión | Resumen por rol y, si la cuenta tiene persona enlazada, sus últimas 10 marcas. |
| `GET` | `/marcas` | sesión | Marcas. `?worker_code=` sólo para supervisor y administrador. |
| `GET` | `/corregir-marca` | supervisor · admin | Pantalla de corrección: `?worker_code=` y `?dia=` (AAAA-MM-DD; vacío = el último día con marcas). Muestra las marcas del día y, por cada una, quién la corrigió y por qué. |
| `POST` | `/corregir-marca` | supervisor · admin | Corrige una marca: `_csrf`, `marca` (uid), `tipo`, `hora` (HH:MM) y `motivo`. `303` → `/corregir-marca?error=<motivo>&worker_code=…&dia=…`. |
| `GET` | `/admin/trabajadores` | admin | Lista y formulario de alta. |
| `POST` | `/admin/trabajadores` | admin | Alta de persona + cuenta (`codigo`, `nombre`, `acceso`, `rol`, `contrasena`, `pin`). |
| `POST` | `/admin/trabajadores/<code>/desactivar` | admin | `active = false`. No borra nada. |
| `POST` | `/admin/trabajadores/<code>/activar` | admin | `active = true`. |
| `POST` | `/admin/trabajadores/<code>/clave` | admin | Restablece contraseña, limpia intentos y cierra sus sesiones. |
| `GET` | `/admin/centros` | admin | Lista y formulario de alta. |
| `POST` | `/admin/centros` | admin | Alta de centro (`codigo`, `nombre`, `zona` IANA). |
| `POST` | `/admin/centros/<code>/desactivar` · `/activar` | admin | `site.active`. |

Todas las respuestas llevan `Cache-Control: no-store` y `X-Hora-Del-Servidor` en ISO 8601
con microsegundos: es el `now()` de PostgreSQL, no el reloj del proceso web.

## Sesión y CSRF

- Cookie `oci_sesion`, 64 caracteres hex. La base guarda **sólo su SHA-256**: de la tabla no
  sale una cookie viva.
- Atributos: `HttpOnly`, `SameSite=Lax`, `Path=/` y `Secure` cuando la petición llega por
  HTTPS (`X-Forwarded-Proto: https` cuenta).
- Caducidad deslizante de 12 h, escrita con la hora de la base. Sin cookie viva se abre una
  sesión **anónima**, porque el formulario de entrada necesita su `_csrf` antes de saber
  quién es.
- Al entrar se estrenan token y `_csrf`; la cookie anterior deja de abrir nada (eso cierra la
  fijación de sesión). Al salir, la fila se borra.
- Todo `POST` exige `_csrf`; se compara con `hash_equals`. Un `POST` con CSRF caducado no
  cambia estado: contesta `303` con `?error=csrf`.
- `_idem` es la idempotencia de `POST /fichar` y vive en la tabla `punch_idem` (0004): la
  clave es por trabajador, así que el mismo valor de dos personas distintas no es el mismo
  envío. Se compara byte a byte y su forma está acotada (`[A-Za-z0-9._:-]`, hasta 128
  caracteres); una clave con otra forma no protege de nada, así que se rechaza con
  `?error=idem` en vez de ignorarla.

## Fichaje: qué se escribe y con qué hora

`POST /fichar` no guarda nada por su cuenta: arma un `PunchRecord` y lo pasa por
`Ledger::appendPunch()`. Tres reglas, y ninguna se negocia con el cliente:

1. **La hora la pone PostgreSQL** (`now()`), en UTC y con microsegundos. `occurred_at` no
   se lee del formulario: mandarlo no cambia nada (lo fija `FicharHttpTest`).
2. **El día de trabajo (`shift_date`) es el del calendario del centro**, calculado por la
   base con `site.timezone`. Ese día entra en el hash, así que no puede salir del reloj de
   nadie. El centro es el `centro` del formulario (el token del terminal) o, si sólo hay
   uno activo, ése; con varios y sin decirlo, la marca se rechaza con `?error=centro`.
3. **Un envío repetido no crea otra marca.** Dos redes: el `_idem` (para siempre) y la
   ventana de 60 s por trabajador y tipo. Las dos contestan `303` a la marca que ya existe,
   con `&duplicada=1`. Esto no es comodidad: el libro es append-only, así que una marca de
   más **no se puede borrar**; sólo se puede no crear. Por eso el chequeo y el `INSERT`
   van en una transacción con un cerrojo por clave (`pg_advisory_xact_lock`), y no en un
   «leer y luego insertar» que dos peticiones simultáneas pueden romper.

Un `POST` de una cuenta sin persona enlazada (un administrador) contesta
`?error=sinpersona`: no hay marca que escribir. Desactivar a una persona o a un centro corta
el fichaje en la petición siguiente, con `?error=inactiva`.

Un `tipo` que no es uno de los seis contesta `?error=tipo` y no se traduce a nada.

## Corrección de marcas (`GET`/`POST /corregir-marca`)

Corregir **no edita la marca**: `Ledger::correctPunch()` inserta una marca nueva con
`supersedes_uid` y una fila en `punch_correction` con autor, motivo y el hash de lo
corregido, en una sola transacción. La fila original queda intacta y su estado «corregida»
se lee de `punch_status`, no de una columna que alguien actualice (`docs/EVIDENCE.md` §1).
La aplicación no tiene ninguna ruta que haga `UPDATE` o `DELETE` sobre `punch`, y la base
tampoco lo permitiría: el trigger de la `0002` rechaza la mutación incluso al dueño de la
tabla (`tests/AppendOnlyTest.php`).

Lo que decide la puerta, y no el formulario:

1. **Quién**: el autor guardado es el `code` de la cuenta de la sesión. El formulario no
   tiene campo de autor; si llega uno, se ignora (lo fija
   `CorreccionHttpTest::testTheAuthorIsTheSessionEvenIfTheFormSaysAnotherName`).
2. **El motivo es obligatorio**: vacío, sólo espacios o de menos de 3 caracteres contesta
   `?error=motivo` y no se escribe nada. Tope de 1000 caracteres, el de la tabla.
   El texto se guarda **tal como se escribió**: no se normaliza a NFC a propósito, porque
   el motivo entra en el hash de la corrección y normalizarlo ataría el hash a que el
   servidor que recalcule tenga `ext-intl` (`docs/EVIDENCE.md` §3).
3. **La hora corregida es la del centro**: `hora` es HH:MM del calendario de
   `site.timezone` y la convierte PostgreSQL con `AT TIME ZONE`, igual que la hora de un
   fichaje. PHP no hace aritmética de zonas horarias aquí. El `shift_date` **no** cambia:
   se corrige el día en que se marcó, no se traslada la marca a otro día.
4. **Sólo el último eslabón**: una marca que ya tiene corrección contesta
   `?error=yacorregida` y no se toca; se corrige la marca que la sustituye. La base lo
   impone igual (`UNIQUE (punch_correction.corrects_uid)` y
   `UNIQUE (punch.supersedes_uid)`), así que dos supervisores a la vez no pueden partir la
   cadena en dos ramas: el que pierde recibe el mismo aviso.
5. **No se cambia de persona ni de centro**: la marca sustituta toma trabajador y centro de
   la marca corregida, no del formulario. El `origin` también se conserva: describe el canal
   del acto que se corrige, y quién corrigió se lee en `punch_correction.author`.

La pantalla lista las marcas del día con su hora local, su hora UTC, el tipo, el origen y el
estado, y por cada marca corregida muestra **autor, fecha y motivo**. El único formulario
que escribe en esa pantalla apunta a `/corregir-marca`: no hay botón de editar ni de borrar.

## `GET /api/estado`

La forma es la de `web/docs/API-CONTRACT.md`, y la sirve PHP desde el libro real:

- `servidor` (`ahoraUtc`, `zona`, `dia`): el `now()` de PostgreSQL y el día del calendario
  del centro. La misma hora viaja en la cabecera `X-Hora-Del-Servidor` de **todas** las
  respuestas, no sólo de ésta.
- `trabajador` / `centro` / `turno` / `ultima` / `periodo`: si hay sesión con persona
  enlazada; `periodo` son sus 40 marcas más recientes, con `autor`, `motivo` y `corrigeA`
  cuando alguna es corrección. Sin sesión, `null` y listas vacías.
- `acciones`: qué se puede hacer ahora y con qué palabras (la misma tabla que ya usa la
  interfaz, para que la pantalla no tenga que saber de estados).
- `formulario`: `csrf`, `idem` y `destino`. Se emite **también sin identidad**.
- `confirmacion`: sólo si `?marca=<id>` es una marca **de quien está identificado**. La de
  otra persona no se confirma ni se insinúa: devuelve `null`.
- `sellado`: `{activo: false, enCola: <marcas sin sello>}`. Sin transporte al PSC (otra
  pieza) no hay sello, y `estado` de cada marca es `en_cola`. La pantalla sólo dice
  «con constancia de tiempo» cuando hay token.

`centro.token` es el `code` del centro en esta versión: es único, estable y ya sirve de
segmento de URL en el terminal.

## Errores

`?error=` con estos códigos: `csrf`, `credenciales`, `bloqueo`, `inactiva`, `sesion`,
`datos`, `existe`, `alta`, `cambio`, `tipo`, `centro`, `idem`, `sinpersona`, y los de la
corrección: `motivo`, `marca`, `yacorregida`, `hora`, `dia`, `corregida`. La pantalla los
traduce; el detalle de `datos` viaja en `?motivo=` y se escapa al pintarse.

La contraseña se verifica **antes** de mirar si la cuenta está activa, así que «inactiva» no
sirve para descubrir qué códigos existen. Cinco fallos consecutivos bloquean la cuenta cinco
minutos, y el bloqueo lo escribe PostgreSQL con su propio reloj.

## Roles

| Rol | Ve sus marcas | Ve marcas de otros | Corrige marcas | Administra personas y centros |
|---|---|---|---|---|
| `worker` | sí | no (403) | no (403) | no (403) |
| `supervisor` | sí | sí | sí | no (403) |
| `admin` | si tiene persona enlazada | sí | sí | sí |

El rol y la persona se leen de la base **en cada petición**: desactivar a alguien corta su
sesión en el siguiente clic, sin esperar a que caduque la cookie.

## Base de datos

`0003_auth` añade `account`, `session` y `site.active`. Estas tablas **no son evidencia**: se
actualizan y se borran (sesiones), por eso no llevan los triggers de la `0002`.

`0004_idem` añade `punch_idem`: qué marca contestó a qué `_idem`, con índice único por
trabajador y clave, y una referencia a la marca (que existe siempre). Tampoco es evidencia y
se puede purgar. La clave **no** vive en `punch`: el documento canónico v1 está cerrado en
nueve campos, y añadirle uno que depende del cliente cambiaría el hash de todas las marcas,
incluidas las ya emitidas.

El rol de la aplicación sigue la regla de `docs/EVIDENCE.md` §6: `INSERT`, `SELECT` y
`REFERENCES` sobre las tablas del libro, y nada más. Dar de baja a una persona es un `UPDATE`
sobre `worker`/`site`, que son datos maestros, no evidencia.

## Lo que falta y dónde encaja

- Terminal por PIN (`POST /t/<centro>/identificar` y `POST /t/<centro>/fichar`): la tabla
  `account.pin_hash` ya guarda el PIN de 4 dígitos como hash y `punch.origin` admite
  `terminal`; faltan las rutas y su límite de intentos por IP y centro. `POST /fichar` ya
  acepta el `centro` del terminal, así que la ruta sólo tiene que resolverlo del enlace.
- Sellado (transporte al PSC y cola de reintentos): hoy `sellado.activo` es `false` y toda
  marca queda `en_cola`. El refrendo (A.4.2.f) y el reintento son de esa pieza.
- Corrección de marcas: hecha. `Ledger::correctPunch()` se sirve por `POST /corregir-marca`
  con autor de la sesión y motivo obligatorio, y la pantalla de supervisión es
  `GET /corregir-marca`. Lo que **no** entra en la v1: flujo de aprobación con dos firmas y
  notificaciones por correo (fuera de alcance de la pieza).
- Informes por periodo: `GET /api/estado` sirve las 40 marcas más recientes de una persona;
  filtrar por fechas, centro y departamento, y exportar CSV, es de otra pieza.

## Lo que esta pieza **no** decide

- **Turnos**: nadie inserta en `shift`. `Ledger::activeShiftId()` sigue leyendo lo que haya y
  devuelve `null`; el turno abierto se deriva de las marcas, no de esa tabla.
- **Personas y centros**: la v1 no enlaza a una persona con un centro (no hay tabla), así que
  el centro de una marca lo dice la petición, o es el único activo. Cuando haya tabla, ese
  será el sitio: `Fichaje::site()`.
