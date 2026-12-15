# Capa HTTP de la v1 (piezas 1 y 2)

Lo que hoy sirve PHP: sesión, entrada y salida, y alta de personas y centros. El fichaje
(`POST /fichar`), el terminal por PIN, el sellado y los informes son de otras piezas; esta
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
| `GET` | `/salud` | público | `{ok, ahora_utc, php}`. Sin sesión y sin tocar la base más que para la hora. |
| `GET` | `/entrar` | público | Formulario de entrada (`_csrf`, `codigo`, `contrasena`). |
| `POST` | `/entrar` | público | Verifica contraseña. `303` → `/panel`, o `303` → `/entrar?error=<motivo>`. |
| `POST` | `/salir` | sesión | Exige `_csrf`. Borra la sesión y la cookie. `303` → `/entrar`. |
| `GET` | `/panel` | sesión | Resumen por rol y, si la cuenta tiene persona enlazada, sus últimas 10 marcas. |
| `GET` | `/marcas` | sesión | Marcas. `?worker_code=` sólo para supervisor y administrador. |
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
- `_idem` (idempotencia del doble envío) **no** es de esta pieza: el contrato de la interfaz
  lo usa en `POST /fichar`, que crea marcas. Aquí no hay ninguna ruta que cree dos veces lo
  mismo, y los códigos repetidos los rechaza la base.

## Errores

`?error=` con estos códigos: `csrf`, `credenciales`, `bloqueo`, `inactiva`, `sesion`,
`datos`, `existe`, `alta`, `cambio`. La pantalla los traduce; el detalle de `datos` viaja en
`?motivo=` y se escapa al pintarse.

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

`0003_auth` añade `account`, `session` y `site.active`. Estas tablas **no son evidencia**: se
actualizan y se borran (sesiones), por eso no llevan los triggers de la `0002`.

El rol de la aplicación sigue la regla de `docs/EVIDENCE.md` §6: `INSERT`, `SELECT` y
`REFERENCES` sobre las tablas del libro, y nada más. Dar de baja a una persona es un `UPDATE`
sobre `worker`/`site`, que son datos maestros, no evidencia.

## Lo que falta y dónde encaja

- `POST /fichar` con `Ledger::appendPunch()` y `now()` de PostgreSQL (pieza 3). Al crearlo
  hay que comprobar `site.active` y `worker.active` antes de insertar.
- `_idem` y la ventana de 60 s contra el doble envío: se implementan en esa misma ruta.
- Terminal por PIN (`POST /t/<centro>/identificar`): `account.pin_hash` ya guarda el PIN de
  4 dígitos como hash; falta la ruta y su límite de intentos por IP y centro.
