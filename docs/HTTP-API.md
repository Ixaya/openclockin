# Capa HTTP de la v1 (piezas 1, 2, 3, 6, 7 y 8)

Lo que hoy sirve PHP: sesión, entrada y salida, alta de personas y centros, el fichaje
(`POST /fichar`, que escribe en el libro por `Ledger::appendPunch()`), el estado que pinta
la pantalla (`GET /api/estado`), el informe de horas del periodo con su CSV
(`GET /informe`, `GET /informe.csv`), el recibo descargable de una marca
(`GET /recibos/<punch_uid>`) y la corrección de marcas con autor y motivo
(`GET`/`POST /corregir-marca`). El terminal por PIN y el sellado son de otras piezas; esta
capa deja el sitio donde encajan.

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
| `GET` | `/salud` | público | `{ok, ahora_utc, php, sellado}`. Sin sesión. `sellado` dice qué proveedor firma, cuánto hay en cola y cuándo fue el último sello bueno (`docs/SEALING.md` §5); si el diagnóstico falla, `ok` sigue en `true` y el motivo va en `sellado.error`. |
| `GET` | `/entrar` | público | Formulario de entrada (`_csrf`, `codigo`, `contrasena`). |
| `POST` | `/entrar` | público | Verifica contraseña. `303` → `/panel`, o `303` → `/entrar?error=<motivo>`. |
| `POST` | `/salir` | sesión | Exige `_csrf`. Borra la sesión y la cookie. `303` → `/entrar`. |
| `GET` | `/fichar` | sesión | Página de fichaje sin JavaScript: turno abierto, botones y confirmación de la marca. |
| `POST` | `/fichar` | sesión | Ficha: `_csrf`, `_idem`, `tipo` y, opcional, `centro`. `303` → `/fichar?marca=<id>`. |
| `GET` | `/api/estado` | público (identidad si hay sesión) | Todo lo que pinta una pantalla, con el contrato de `web/docs/API-CONTRACT.md`. Admite `?marca=<id>` y `?centro=<code>`. |
| `POST` | `/api/alternativos` | token de terminal (`X-Terminal-Token`) | Entrega la cola del kiosko (`{"eventos":[…]}`). Exige firma HMAC por evento; incorpora una sola vez por `event_uid` y conserva la hora original. `503` si falta clave o token en la instalación; `401` si el token no cuadra. |
| `GET` | `/admin/alternativas` | admin | Bandeja del registro alternativo: pendientes e incorporadas, con desvío del reloj y hora de incorporación. |
| `GET` | `/registro.csv` · `/registro.json` | sesión (alcance por rol) | Documento de la Disposición Cuarta: una fila por marca con `origen_registro` (`en_linea` / `alternativo`), desvío y hora de incorporación. |
| `GET` | `/panel` | sesión | Resumen por rol y, si la cuenta tiene persona enlazada, sus últimas 10 marcas. |
| `GET` | `/marcas` | sesión | Marcas. `?worker_code=` sólo para supervisor y administrador. |
| `GET` | `/informe` | sesión | Informe de horas e incidencias del periodo. `?desde=&hasta=` o `?periodo=semana\|quincena\|mes`; `?centro=` y `?trabajador=` acotan. |
| `GET` | `/informe.csv` | sesión | El mismo informe en CSV. Mismos parámetros; la fila de totales va después de cada trabajador. |
| `GET` | `/recibos/<punch_uid>` | sesión (alcance por rol) | Descarga el paquete de evidencia de una marca (`openclockin/evidence/v1`) para verificarlo **fuera** de aquí con `bin/verify-receipt`. Un trabajador sólo descarga los suyos (403 en los de otra persona). |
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

## Recibo descargable (`GET /recibos/<punch_uid>`)

El paquete de evidencia de una marca, para que la persona (o quien la inspeccione) lo tenga
en papel y lo pueda comprobar **sin nuestra base y sin nuestra red**.

- **Quién**: sesión obligatoria y el mismo alcance que `/marcas`. Un `worker` sólo descarga
  sus recibos; el de otra persona es `403` (`supervisor` y `admin` pueden cualquiera).
  Identificador que no es un uuid, o marca que no existe: `404`. `POST`: `405`.
- **Qué se sirve**: el texto exacto que se registró en `evidence_bundle`, sin reserializar.
  Cabeceras: `application/json; charset=UTF-8` y
  `Content-Disposition: attachment; filename="recibo-<punch_uid>.json"`.
- **Cada descarga se registra**: el paquete se emite por `Ledger::issueEvidenceBundle()` y
  queda inmutable en `evidence_bundle` con su SHA-256. Bajar el mismo recibo dos veces
  registra dos emisiones del mismo paquete (mismo hash: el paquete no depende del momento).
- **Formato** (`openclockin/evidence/v1`, claves ordenadas por `CanonicalJson`):

```json
{
  "attests": {"gen_time": "…", "occurred_at": "…"},
  "canon": "openclockin/evidence/v1",
  "record": {
    "canonical": "{\"canon\":\"openclockin/punch/v1\",…}",
    "kind": "in", "origin": "web", "occurred_at": "2026-12-13T14:03:07.123456Z",
    "punch_uid": "3f1c9f3a-…", "sha256": "<sha256 del documento canónico>",
    "shift_date": "2026-12-13", "site_code": "MTY-01", "worker_code": "EMP-001"
  },
  "seal": {
    "gen_time": "2026-12-13T07:47:09.000000Z", "message_imprint": "<el mismo sha256>",
    "level": "psc_nom151", "statement": "Constancia de conservación NOM-151: …",
    "policy_oid": "…", "serial_number": "…", "token": "<base64 del token, tal cual llegó del PSC>",
    "token_sha256": "…", "tsa_subject": "…"
  },
  "seal_refreshes": [],
  "corrections": [],
  "anchors": [
    {
      "anchored_at": "2026-12-22T14:17:09Z", "attested_at": null,
      "digest": "<el mismo sha256 de record>",
      "headers": {}, "kind": "opentimestamps", "level": "public_anchor",
      "note": "Esta prueba lleva sólo la huella SHA-256 del documento …",
      "proof": "<base64 del .ots>", "proof_sha256": "…",
      "provider_code": "opentimestamps-pool", "state": "pending",
      "statement": "Anclaje público: la huella SHA-256 de este documento … no es una constancia NOM-151, …"
    }
  ]
}
```

  `seal` es `null` mientras la marca no tenga constancia: el recibo se sirve igual y se
  verifica como «marca sin constancia», no como error. `seal.level` dice qué nivel tiene ese
  token (`psc_nom151` o `test`) y `seal.statement` lleva su frase completa: `level` solo no
  significa nada fuera del producto y el recibo se lee años después. La frase es la misma del
  catálogo del anclaje (`SealLevel::STATEMENTS`), así que una corrección de redacción se aplica a
  las dos pruebas a la vez. `anchors` (lista, puede ir vacía) lleva las pruebas de
  anclaje público con su nivel (`public_anchor`), su estado (`pending` / `confirmed`), la
  frase que las presenta (`statement`) y una nota que explica cómo comprobarla sin nosotros
  (`note`): un anclaje público **nunca** se presenta como constancia
  (`docs/ANCHORING.md`).

- **Las dos horas, y qué acredita cada una.** El bloque `record.occurred_at` es el instante
  que el servidor asignó a la marca: lo que lo protege es el registro del libro append-only,
  no el sello. `seal.gen_time` es cuándo se emitió el sello —el PSC, o la TSA de pruebas si el
  nivel es `test`—: prueba que el documento existía **con ese contenido desde entonces**, no
  que la persona estuviera ahí a la hora marcada. Las dos frases viajan en `attests` y se
  imprimen al verificar; sin esa distinción el recibo miente por omisión.
- **El token se entrega tal cual llegó** del PSC (A.4.1): no se reescribe ni se reserializa.
- **Verificación**: `bin/verify-receipt <recibo.json> --cafile <psc-ca.pem>`, en cualquier
  máquina, sin PostgreSQL. Detalle en `docs/EVIDENCE.md` §5.1.

## Registro alternativo (`POST /api/alternativos`, `GET /admin/alternativas`, `GET /registro.csv|json`)

Captura sin red (STPS, Disposición Séptima, fracción VI): ver `docs/ALTERNATIVO.md`. Lo que decide
esta capa:

- **Quién entrega**: `X-Terminal-Token` comparado con `hash_equals` contra
  `OPENCLOCKIN_ALTERNATIVE_TOKEN`. Sin token configurado, el endpoint contesta `503` y no hay
  camino abierto «por comodidad».
- **Que no se tocó**: cada evento trae `signature` (HMAC-SHA256 sobre los campos de captura con
  `OPENCLOCKIN_ALTERNATIVE_KEY`). Un evento sin firma válida va a `rechazadas` y no toca la base.
  Sin clave, `503 sin_clave`.
- **Una sola vez**: `event_uid` es la PK de `alternative_event` y el uid de la marca. Un segundo
  envío contesta `duplicadas` y no crea filas; no hay «leer y luego insertar».
- **La hora no se reescribe**: `occurred_at` es la hora original declarada; `incorporated_at` se
  sella con `now()` y el desvío del reloj viaja en `clock_offset_seconds`. La marca entra por
  `Ledger::appendPunch()` con `origin` `terminal` (kiosko) o `api` (fichero).

```json
{"eventos":[{"event_uid":"…","terminal_code":"KIOSCO-1","worker_code":"EMP-001",
 "site_code":"MTY-01","tipo":"entrada","occurred_at":"2026-12-22T18:48:16.032000Z",
 "captured_at":"2026-12-22T18:58:16.032000Z","clock_reference_at":"2026-12-22T18:48:15.032000Z",
 "clock_offset_seconds":600,"source":"kiosk","signature":"<64 hex>"}]}
```

Respuesta: `{incorporadas:[uid…], duplicadas:[uid…], rechazadas:[{event_uid,motivo}], marcas:{…}}`.
El kiosko borra de su cola lo incorporado y lo duplicado; lo rechazado se queda para revisarlo.

El fichero de contingencia usa la misma forma (`source: "file"`) y se importa con
`bin/import-alternativas --file=…` (JSON o CSV). El CSV lleva las mismas columnas más `signature`.
Importar dos veces el mismo fichero da `duplicadas` y **cero filas nuevas**.

El documento de la Disposición Cuarta (`/registro.csv`, `/registro.json`) se arma desde el libro y
la bandeja: cada fila dice `origen_registro` y, si fue alternativo, `desvio_reloj_segundos`,
`capturado_en`, `referencia_reloj` e `incorporado_en`. No inventa CURP, RFC ni puesto: si la
instalación declara `OPENCLOCKIN_PATRON_*`, salen; si no, el patrón los completa al entregar.

## Lo que esta pieza **no** decide

- **Turnos**: nadie inserta en `shift`. `Ledger::activeShiftId()` sigue leyendo lo que haya y
  devuelve `null`; el turno abierto se deriva de las marcas, no de esa tabla.
- **Personas y centros**: la v1 no enlaza a una persona con un centro (no hay tabla), así que
  el centro de una marca lo dice la petición, o es el único activo. Cuando haya tabla, ese
  será el sitio: `Fichaje::site()`.
