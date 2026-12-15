# Capa HTTP de la v1 (piezas 1, 2, 3 y 7)

Lo que hoy sirve PHP: sesión, entrada y salida, alta de personas y centros, el fichaje
(`POST /fichar`, que escribe en el libro por `Ledger::appendPunch()`), el estado que pinta
la pantalla (`GET /api/estado`) y el informe de horas del periodo con su CSV
(`GET /informe`, `GET /informe.csv`). El terminal por PIN, el sellado y la corrección de
marcas son de otras piezas; esta capa deja el sitio donde encajan.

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
| `GET` | `/salud` | público | `{ok, migraciones, trabajadores}`. Sin sesión, `no-store`, y **200 sólo si** la base contesta, las migraciones están al día y la semilla del demo está puesta; si no, `503` con `{ok:false, motivo}` (`base` · `migraciones` · `semilla`). Es el healthcheck del contenedor y la verificación del reinicio diario (ver `docs/DEMO.md`). |
| `GET` | `/entrar` | público | Formulario de entrada (`_csrf`, `codigo`, `contrasena`). |
| `POST` | `/entrar` | público | Verifica contraseña. `303` → `/panel`, o `303` → `/entrar?error=<motivo>`. |
| `POST` | `/salir` | sesión | Exige `_csrf`. Borra la sesión y la cookie. `303` → `/entrar`. |
| `GET` | `/fichar` | sesión | Página de fichaje sin JavaScript: turno abierto, botones y confirmación de la marca. |
| `POST` | `/fichar` | sesión | Ficha: `_csrf`, `_idem`, `tipo` y, opcional, `centro`. `303` → `/fichar?marca=<id>`. |
| `GET` | `/api/estado` | público (identidad si hay sesión) | Todo lo que pinta una pantalla, con el contrato de `web/docs/API-CONTRACT.md`. Admite `?marca=<id>` y `?centro=<code>`. |
| `GET` | `/panel` | sesión | Resumen por rol y, si la cuenta tiene persona enlazada, sus últimas 10 marcas. |
| `GET` | `/marcas` | sesión | Marcas. `?worker_code=` sólo para supervisor y administrador. |
| `GET` | `/informe` | sesión | Informe de horas e incidencias del periodo. `?desde=&hasta=` o `?periodo=semana\|quincena\|mes`; `?centro=` y `?trabajador=` acotan. |
| `GET` | `/informe.csv` | sesión | El mismo informe en CSV. Mismos parámetros; la fila de totales va después de cada trabajador. |
| `GET` | `/api/admin/portal` | supervisor · admin | El día del equipo en JSON: trabajadores, entrada, salida, en curso y las marcas con su estado de sello. `?dia=AAAA-MM-DD` y `?centro=<code>`. Sin sesión, `401`; un trabajador, `403`. |
| `GET` | `/api/informe` | sesión | El mismo informe de `/informe`, en JSON, con las etiquetas de las incidencias de la propia pieza. Mismos parámetros y mismo alcance por rol. |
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
`datos`, `existe`, `alta`, `cambio`, `tipo`, `centro`, `idem`, `sinpersona`. La pantalla los
traduce; el detalle de `datos` viaja en `?motivo=` y se escapa al pintarse.

La contraseña se verifica **antes** de mirar si la cuenta está activa, así que «inactiva» no
sirve para descubrir qué códigos existen. Cinco fallos consecutivos bloquean la cuenta cinco
minutos, y el bloqueo lo escribe PostgreSQL con su propio reloj.

## Roles

| Rol | Ve sus marcas | Ve marcas de otros | Administra personas y centros |
|---|---|---|---|
| `worker` | sí | no (403) | no (403) |
| `supervisor` | sí | sí | no (403) |
| `admin` | si tiene persona enlazada | sí | sí |

El rol y la persona se leen de la base **en cada petición**: desactivar a alguien corta su
sesión en el siguiente clic, sin esperar a que caduque la cookie.

## Base de datos

`0004_auth` añade `account`, `session` y `site.active`. Estas tablas **no son evidencia**: se
actualizan y se borran (sesiones), por eso no llevan los triggers de la `0002`.

`0005_idem` añade `punch_idem`: qué marca contestó a qué `_idem`, con índice único por
trabajador y clave, y una referencia a la marca (que existe siempre). Tampoco es evidencia y
se puede purgar. La clave **no** vive en `punch`: el documento canónico v1 está cerrado en
nueve campos, y añadirle uno que depende del cliente cambiaría el hash de todas las marcas,
incluidas las ya emitidas.

`0006_seal_job` añade `seal_job`, la cola de sellado: se crea en la misma transacción que la
marca y sí se actualiza. El contrato de `/api/estado` no cambia, pero dos campos dejan de ser
constantes: `sellado.activo` dice si hay un PSC configurado (`OPENCLOCKIN_PSC_URL`) y
`sello.intentos` dice los intentos que la cola lleva gastados en esa marca. Mientras no haya
sello, la marca sigue diciendo `en_cola`, nunca `sellada`. Detalle en `docs/SEALING.md`.

El rol de la aplicación sigue la regla de `docs/EVIDENCE.md` §6: `INSERT`, `SELECT` y
`REFERENCES` sobre las tablas del libro, y nada más. Dar de baja a una persona es un `UPDATE`
sobre `worker`/`site`, que son datos maestros, no evidencia.

## Portal administrativo (`GET /api/admin/portal`)

Lo que pintan las tres pantallas del panel (`/admin`, `/admin/turnos` y, con
`GET /api/informe`, `/admin/informe`), en una sola respuesta y **sólo leyendo** el libro. Es de
supervisor y administrador: un trabajador recibe `403` y sin sesión es `401` (el que pregunta es
un cliente JSON, y un `303` a un formulario de entrada no le sirve de nada).

```json
{
  "servidor": { "ahoraUtc": "…Z", "zona": "America/Mexico_City", "dia": "2026-12-15" },
  "dia": "2026-12-15",
  "centro": { "id": "DEMO-01", "nombre": "Centro Sintético DEMO-01", "token": "DEMO-01" },
  "sellado": { "activo": false },
  "trabajadores": [{
    "codigo": "EMP-001", "nombre": "Trabajadora de Prueba 01", "activo": true,
    "estado": "en_turno", "entrada": "09:00", "salida": null, "enCurso": true,
    "ultima": { "tipo": "entrada", "etiqueta": "entrada", "dia": "2026-12-15",
                "horaLocal": "09:00", "servidorUtc": "…Z",
                "sello": { "estado": "en_cola", "folio": null, "politica": null,
                           "selloUtc": null, "intentos": 0 } },
    "marcas": [/* las del día, en orden, con su centro y su sello */]
  }],
  "totales": { "trabajadores": 6, "enTurno": 1, "sinTurno": 5, "marcas": 1 }
}
```

Tres cosas que este contrato decide, y por qué:

1. **No hay horas trabajadas aquí.** Se derivan sólo `entrada` (primera marca `in` vigente del
   día), `salida` (última `out` vigente) y `enCurso` (el día termina con el tramo abierto: la
   última entrada o salida es una entrada; la misma condición con la que el informe cierra el
   día con `jornada_incompleta`). `enCurso` **no** es «hay entrada y no hay salida»: quien sale
   a las 12:00 y vuelve a las 13:00 tiene `salida` y está en turno. El tiempo trabajado, el de
   `GET /api/informe`, para que las dos pantallas no puedan contar cosas distintas.
2. **El día y las horas locales los pone PostgreSQL.** `?dia=` por omisión es el del calendario
   del centro (`site.timezone`), el mismo que entraría en `shift_date`; `horaLocal` es la hora
   del centro. Un `?dia=` imposible (2026-02-30) contesta `400`, no un día vacío.
3. **El sello se publica como está.** `estado` es `sellada` sólo si hay token en `seal`; si no,
   `en_cola` con los intentos que lleva la cola. `sellado.activo` es `false` mientras no haya PSC
   configurado, así que la pantalla dice «Sello de pruebas» y nunca «Sellada».

Entran todos los trabajadores de la base, también los desactivados (`activo: false`): el portal
es la lista de la base, y esconder a alguien escondería marcas que existen.

`GET /api/informe` devuelve exactamente lo que `Informe::build()` da a la pantalla de `/informe`
(`periodo`, `trabajadores` con sus `dias`, `totales`) más `incidencias_etiqueta`, que son las
etiquetas en español de las incidencias publicadas por la pieza. El informe no se recalcula en
otra capa: la pantalla `/admin/informe` pinta esos números tal cual.

## Lo que falta y dónde encaja

- Terminal por PIN (`POST /t/<centro>/identificar` y `POST /t/<centro>/fichar`): la tabla
  `account.pin_hash` ya guarda el PIN de 4 dígitos como hash y `punch.origin` admite
  `terminal`; faltan las rutas y su límite de intentos por IP y centro. `POST /fichar` ya
  acepta el `centro` del terminal, así que la ruta sólo tiene que resolverlo del enlace.
- Sellado (transporte al PSC y cola de reintentos): hoy `sellado.activo` es `false` y toda
  marca queda `en_cola`. El refrendo (A.4.2.f) y el reintento son de esa pieza.
- Corrección de marcas (`supersedes` + `punch_correction`): `Ledger::correctPunch()` existe y
  `GET /api/estado` ya devuelve `autor`, `motivo` y `corrigeA` en el periodo; falta la ruta.

## Informe de horas (`GET /informe` y `GET /informe.csv`)

Lo que el patrón mira cada quincena: cuánto trabajó cada persona en un periodo, y qué días
tienen algo raro. Nada más: **no** clasifica horas extra (ni dobles ni triples, ni compara con
la LFT) y no calcula nómina. El informe muestra tiempo trabajado e incidencias.

### Periodo

- `?desde=AAAA-MM-DD&hasta=AAAA-MM-DD`: rango libre, inclusivo, sobre el **día de trabajo** de
  cada marca (`shift_date`), no sobre el instante. Una marca de las 23:30 del día 15 es del 15.
- `?periodo=semana|quincena|mes`: preset, y entonces las fechas sueltas se ignoran. `semana` es
  de lunes a domingo; `quincena`, del 1 al 15 o del 16 al último del mes (el ciclo de nómina
  mexicano); `mes`, el mes completo. Sin nada de esto se informa de la **quincena en curso**.
- El "hoy" del preset lo da PostgreSQL en la zona del centro filtrado (`site.timezone`) o, sin
  filtro, en `OPENCLOCKIN_TIMEZONE`. El rango resuelto siempre viaja escrito en la pantalla y en
  el `desde`/`hasta` del CSV: lo que se ve es lo que se consultó.
- Máximo **366 días** por informe; más que eso contesta `400`.

### Filtros y alcance

`?centro=<code>` y `?trabajador=<worker_code>`. Un `worker` sólo ve sus horas: pedir otro
código es `403`, y sin filtro se informa de sí mismo. `supervisor` y `admin` ven a cualquiera.

### Cómo se cuenta (y por qué es contrastable a mano)

1. Se leen las marcas **vigentes**: una corregida no cuenta, cuenta la que la sustituye (la que
   lleva `supersedes_uid`). Es el estado que deriva `punch_status`; la condición se escribe
   sobre `punch` + `punch_correction` porque el rol de la aplicación tiene `SELECT` sobre las
   tablas y no sobre la vista (`docs/EVIDENCE.md` §6).
2. Aritmética entera en **microsegundos UTC**, sin el reloj del proceso y sin fechas de PHP:
   las mismas marcas dan el mismo número.
3. Sólo `in` abre un tramo y sólo `out` lo cierra. `meal_start`/`break_start` lo pausan y
   `meal_end`/`break_end` lo reanudan; el tiempo en pausa no cuenta.
4. Un tramo que queda **abierto** al final del día no suma nada y sale como `jornada_incompleta`:
   el producto no sabe cuándo se fue nadie y suponerlo sería inventar horas.
5. Una marca que cierra o reanuda algo que no está abierto tampoco suma: sale como
   `marca_faltante`. No se rellena el hueco.
6. Un día del periodo sin ninguna marca vigente sale como `dia_sin_marca`. La v1 no conoce el
   calendario laboral de la empresa, así que los descansos semanales también aparecen.
7. Entran en el informe los trabajadores con alguna marca vigente en el periodo y, si se pidió
   `?trabajador=`, ése aunque no tenga ninguna.

Se publica en tres unidades para que nadie tenga que deshacer un redondeo: **segundos** enteros
(truncados, nunca al alza), `HH:MM` truncado a minutos y **horas con dos decimales**
(media al alza). Las horas del día y la entrada/salida se leen en la zona del centro; la
aritmética es UTC.

### Formato del CSV (declarado)

- **UTF-8 con BOM**, fin de línea **CRLF**, separador **`;`**, decimales con **coma** y comillas
  dobles sólo cuando el campo las necesita. Se separa con `;` para que la coma pueda ser el
  decimal y Excel en español abra las columnas sin asistente.
- Cabeceras en español, en este orden:
  `tipo_fila;codigo_trabajador;nombre;centro;dia;entrada;salida;comida_minutos;pausa_minutos;trabajado_hhmm;horas;incidencias`.
- `tipo_fila` es `dia` (una fila por trabajador y día del periodo, incluidas las incidencias) o
  `total` (una por trabajador, con `dia` vacío y el total del periodo). `horas` es la columna que
  se suma en la hoja de cálculo.
- `incidencias` de una fila lleva una o varias, separadas por ` | `, con su etiqueta
  (`jornada incompleta`, `marca faltante`, `día sin marca`) y el detalle.
- Cabeceras HTTP: `Content-Type: text/csv; charset=UTF-8; header=present` y
  `Content-Disposition: attachment; filename="informe-<desde>_<hasta>.csv"`.

## Lo que esta pieza **no** decide

- **Turnos**: nadie inserta en `shift`. `Ledger::activeShiftId()` sigue leyendo lo que haya y
  devuelve `null`; el turno abierto se deriva de las marcas, no de esa tabla.
- **Personas y centros**: la v1 no enlaza a una persona con un centro (no hay tabla), así que
  el centro de una marca lo dice la petición, o es el único activo. Cuando haya tabla, ese
  será el sitio: `Fichaje::site()`.
