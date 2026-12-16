# Demo pública: datos sintéticos, reinicio diario y `GET /salud`

Lo que hay que saber para operar el demo de OpenClockIn sin adivinar nada. Piezas:
`bin/seed-demo` (semilla), `bin/demo-reset` (reinicio), `GET /salud` (salud) y el cron de
`deploy/cron/openclockin-demo-reset`. El despliegue en contenedores es de otra tarjeta.

## Qué es (y qué no es) el demo

- **Datos sintéticos, siempre.** Centro `DEMO-01`, personas `EMP-001…` con nombres
  «Trabajadora de Prueba NN» y 30 días de marcas anteriores. Ni un nombre verosímil, ni un
  correo, ni un teléfono: la semilla es pública y la revisa la auditoría del demo.
- **Se reinicia cada día.** El demo es público y cualquiera puede escribir marcas todo el
  día; el reinicio diario es parte del diseño, no un apaño.
- **Sellos de prueba.** El demo no tiene PSC contratado: sella con el transporte de pruebas
  del proyecto y lo dice en pantalla. **No** es una constancia NOM-151 ni tiene validez
  legal. Un demo que dijera «sellada» sin PSC sería peor que no tener demo.
- **Base separada.** `oc_demo`, en la instancia de PostgreSQL del demo, con roles propios:
  `oc_demo_app` (la aplicación: `INSERT`/`SELECT`/`REFERENCES` sobre el libro, sin DDL),
  `oc_demo_reset` (dueño del esquema, es el único que borra) y `oc_demo_seed` (la semilla).
  Un reinicio del demo **no puede** tocar una base de desarrollo.

## Credenciales del demo

Son públicas a propósito: el demo se recorre sin registro.

| Cuenta | Contraseña | Para qué |
|---|---|---|
| `EMP-001` … `EMP-006` | `demo-publica` | fichar como una de las personas de prueba |
| `admin-demo` | `demo-publica` | superficie administrativa (sin persona enlazada) |

La contraseña se puede cambiar sin tocar código con `OPENCLOCKIN_DEMO_PASSWORD`; el valor
queda documentado aquí porque es público.

**Y se ve en pantalla**: `GET /entrar` escribe las dos cuentas —la de administración y una de
trabajador— con su contraseña, en un bloque que dice «cuentas de demostración», y cada una es
un botón que entra en un clic. No es un atajo de autenticación: se pasa por `POST /entrar`,
el API verifica la contraseña y emite su cookie, y **cada superficie comprueba sesión y rol**.
La clave que se escribe en la pantalla es la del entorno (`OPENCLOCKIN_DEMO_PASSWORD`), leída
en cada petición por `GET /api/demo`; si cambia en el despliegue, la pantalla lo dice al día
siguiente.

## `bin/seed-demo`

```sh
DATABASE_URL=postgres://oc_demo_seed:***@db:5432/oc_demo php bin/seed-demo
php bin/seed-demo --workers=20 --days=30 --quiet    # volumen de referencia: 2.400 marcas
```

Qué deja: 1 centro (`DEMO-01`, `Centro Sintético DEMO-01`, zona `America/Mexico_City`),
6 personas (`EMP-001…EMP-006`, «Trabajadora de Prueba 01…06»), sus cuentas, la cuenta
`admin-demo`, 30 días de marcas anteriores con 4 por día y persona (`in` 09:00,
`meal_start` 13:00, `meal_end` 14:00, `out` 18:00, hora local del centro) y **el día en curso
con vida**: `EMP-001` con la entrada y sin salida (en turno), y `EMP-002` y `EMP-003` con la
jornada cerrada. Un día en curso vacío dejaba el panel del demo en «marcas de hoy 0» en cuanto
alguien entraba.

- Las marcas de hoy son **relativas al reloj de PostgreSQL**, con el instante recortado dentro
  del día local del centro: el reinicio corre a las 04:00 del centro, así que sin el recorte
  una marca «de hace cuatro horas» caería en el día anterior y el panel seguiría vacío. El
  `shift_date` se deriva del mismo instante en la zona del centro, como exige el documento
  canónico.

- **Escribe por la API del producto** (`Ledger::appendPunch()`): el documento canónico y el
  hash los pone el producto. Un `INSERT` a mano no pasaría los triggers de la `0002` y
  dejaría un libro que `bin/verify-chain` no puede verificar.
- **Idempotente.** El centro, las personas y las cuentas chocan contra su código y no hacen
  nada; las marcas se buscan por su clave natural (trabajador + día + tipo) antes de
  escribirlas. Dos ejecuciones seguidas dejan el mismo número de filas.
- Volumen medido con `--workers=20` en el contenedor del demo: 2.400 marcas ⇒ tabla `punch`
  con sus índices 1.272 kB (**542,7 B por marca**) y base completa 9,77 MB. Mismo orden que la
  ficha de recursos (9,47 MB y 563 B por marca, medidos antes de la migración `0004`).

## `bin/demo-reset`

```sh
set -a; . /etc/openclockin/demo.env; set +a
php bin/demo-reset
```

1. Toma un cerrojo `flock` — dos reinicios a la vez se pisarían.
2. `DROP SCHEMA IF EXISTS public CASCADE` + `CREATE SCHEMA public` con el rol de reset.
3. `Migrator::up()`: migraciones `0001…0004`.
4. Re-aplica los permisos al rol de la aplicación (`OPENCLOCKIN_DEMO_APP_ROLE`), porque el
   `DROP SCHEMA` se los lleva por delante. Sin este paso la demo queda viva a medias: el
   esquema está y la aplicación no puede leer ni fichar.
5. Corre la semilla en su propio proceso.

| Salida | Significado |
|---|---|
| `0` | reinicio completo |
| `1` | falló algo (el cron avisa; el log dice qué) |
| `2` | falta configuración (`OPENCLOCKIN_DEMO_RESET_URL`) |
| `3` | ya hay otro reinicio en marcha |

Guarda: sólo actúa sobre la base que diga `OPENCLOCKIN_DEMO_DB` (**por defecto `oc_demo`**).
Si la URL apunta a otra base, se niega y sale con `1` antes de borrar nada.

Variables: `OPENCLOCKIN_DEMO_RESET_URL` (obligatoria), `OPENCLOCKIN_DEMO_DB`,
`OPENCLOCKIN_DEMO_SEED_URL`, `OPENCLOCKIN_DEMO_APP_ROLE`, `OPENCLOCKIN_DEMO_LOCK`,
`OPENCLOCKIN_DEMO_PASSWORD`.

## Cron del reinicio (04:00 America/Mexico_City)

`deploy/cron/openclockin-demo-reset`, instalado en `/etc/cron.d/`:

```
CRON_TZ=America/Mexico_City
0 4 * * * openclockin  set -a; . /etc/openclockin/demo.env; set +a; php /srv/openclockin/bin/demo-reset >> /var/log/openclockin-demo-reset.log 2>&1
```

`CRON_TZ` no es decorativo: sin él el cron dispara a las 04:00 del reloj del sistema (UTC en
el contenedor), que es la jornada anterior en México. La cadena de conexión del rol de reset
vive en `/etc/openclockin/demo.env` (0640), no en el fichero de cron, que es legible por
cualquiera. Con systemd, el equivalente es un timer con
`OnCalendar=*-*-* 04:00:00 America/Mexico_City` y el mismo `EnvironmentFile=`.

## `GET /salud`

Público, sin sesión, `Cache-Control: no-store`. Contesta **200 sólo si** las tres cosas se
cumplen; si no, `503` con el motivo.

```json
{"ok":true,"migraciones":"0004","trabajadores":6}
{"ok":false,"motivo":"semilla","migraciones":"0004","trabajadores":0}
```

| `motivo` | Qué falta |
|---|---|
| `base` | la base no contesta o no hay tabla de migraciones |
| `migraciones` | queda alguna `db/migrations/*.up.sql` sin aplicar (esquema viejo sirviendo código nuevo) |
| `semilla` | no está el centro `DEMO-01` o no hay ni una persona |

No crea la tabla de migraciones ni escribe nada: corre con el rol de la aplicación, que no
tiene DDL. Es lo que mira el healthcheck del contenedor y lo que se consulta para dar por
bueno el reinicio.

## Verificación (lo que hay que pegar cuando alguien pregunte)

```sh
# 1) La semilla es idempotente y el libro verifica
php bin/seed-demo --quiet && php bin/seed-demo --quiet
psql "$DATABASE_URL" -Atc 'SELECT count(*) FROM punch'          # 720 con 6 personas × 30 días
php bin/verify-chain                                            # 0 fallos

# 2) El reinicio deja la demo como nueva y se puede repetir
php bin/demo-reset && php bin/demo-reset

# 3) Después del reinicio, el demo funciona sin tocar nada
curl -sS -o /dev/null -w '%{http_code}\n' http://127.0.0.1/salud                 # 200
curl -sS http://127.0.0.1/salud                                                 # {"ok":true,…}
# y un fichaje nuevo acaba en la confirmación (303 → /fichar?marca=…):
curl -sS -i -c cookies.txt -b cookies.txt http://127.0.0.1/entrar | grep _csrf
```

### Auditoría de datos personales

```sh
grep -REi '[a-z0-9._%+-]+@[a-z0-9.-]+\.[a-z]{2,}|\+?[0-9][0-9 ()-]{8,}' <volcado-de-la-base>
```

Ojo con el segundo patrón: además de teléfonos, encaja con **fechas ISO** (`2026-11-15` es
un dígito seguido de nueve caracteres de `[0-9 -]`). Al revisar la salida hay que separar
las dos cosas: las fechas y los instantes del libro no son datos personales; un número de
teléfono sí. El correo, en cambio, no tiene ese solapamiento y debe salir **cero**.

## Licencia

AGPL-3.0, sin excepciones. El demo sirve el mismo código que se publica; no hay una versión
«de demostración» cerrada. Sin correo saliente y sin datos reales de ninguna empresa.
