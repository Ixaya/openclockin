# Contrato que consume la interfaz de fichaje

Lo que la interfaz necesita del servidor. **Lo sirve el API PHP 8.2 + PostgreSQL del
producto** (`public/index.php` + `src/Http/`, el libro de `feat/punch-ledger` en `a68f39e`);
la interfaz Nuxt sólo pinta y reenvía: no guarda estado, no decide la hora y no habla con
PostgreSQL. Esta lista es la que el API tiene que cumplir para que la pantalla funcione sin
tocarla.

El documento que entra en el hash **no** se define aquí: es la v1 del libro
(`src/PunchCanonicalizer.php`, `docs/EVIDENCE.md` §3). En la interfaz queda una copia de
referencia en `server/utils/dominio.ts`, y `tests/canonico.test.mjs` la ancla al vector del
libro para que se note el día que se separen.

## Formas

```ts
type TipoMarca = 'entrada' | 'salida' | 'comida_inicio' | 'comida_fin' | 'pausa_inicio' | 'pausa_fin'
type Origen    = 'web' | 'terminal'
type EstadoSello = 'sellada' | 'en_cola'

interface Marca {
  id: string
  tipo: TipoMarca
  etiqueta: string            // "salida", "fin de comida"… (lo pinta la interfaz)
  servidorUtc: string         // ISO 8601 en UTC: la hora que manda
  origen: Origen
  hash: string                // SHA-256 hex del documento canónico v1 (§Reglas.3)
  sello: {
    estado: EstadoSello
    folio: string | null      // serialNumber del TSTInfo
    politica: string | null   // OID de política del PSC
    selloUtc: string | null   // genTime
    intentos: number
  }
}

interface Accion {
  tipo: TipoMarca
  etiqueta: string            // texto del botón: "Fichar salida"
  que: string                 // "la salida" → «Vas a fichar la salida.»
  detalle: string
  principal: boolean
}

interface Estado {
  servidor: { ahoraUtc: string; zona: string; dia: string }
  modo: Origen
  trabajador: { id: string; nombre: string } | null
  centro: { id: string; nombre: string; token: string } | null
  turno: { inicioUtc: string; trabajadoSeg: number; enComida: boolean; enPausa: boolean } | null
  ultima: Marca | null
  acciones: { principal: Accion | null; secundarias: Accion[] }
  formulario: { csrf: string; idem: string; destino: string } | null
  confirmacion: { marca: Marca; duplicada: boolean } | null
  sellado: { activo: boolean; enCola: number }
  periodo: (Marca & { autor: string | null; motivo: string | null; corrigeA: string | null })[]
}
```

## Extremos

### `GET /api/estado?marca=<id>&centro=<token>`

Todo lo que pinta una pantalla, en una petición. `marca` pide además la confirmación de
esa marca (sólo si es del trabajador identificado). `centro` resuelve el terminal.

- Cabecera `x-hora-del-servidor: <ISO>` en **todas** las respuestas: la pone el API con
  `now()` de PostgreSQL y la interfaz la reenvía sin tocarla. Es la prueba de que la hora
  que se pinta es del servidor.
- `cache-control: no-store`.
- `formulario` se emite **también sin identidad**: el teclado del terminal necesita su
  token CSRF antes de saber quién es.
- `formulario.destino` es el `action` del `<form>`: `/fichar` en web,
  `/t/<token>/fichar` en terminal.

### `POST /fichar` y `POST /t/<centro>/fichar`

`application/x-www-form-urlencoded` con `_csrf`, `_idem` y `tipo`.

| Caso | Respuesta |
|---|---|
| marca nueva | `303` → `/fichar?marca=<id>` (o `/t/<centro>?marca=<id>`) |
| mismo `_idem`, o mismo tipo dentro de 60 s | `303` → misma `marca` + `&duplicada=1`, **sin crear otra** |
| sin CSRF válido | `303` → `?error=csrf` |
| `tipo` desconocido | `303` → `?error=tipo` |
| sin sesión | `303` → `/entrar?motivo=sesion` |

Reglas del servidor, no de la interfaz:

1. La hora la pone el servidor (`now()` de PostgreSQL, una sola consulta por escritura).
   Nunca llega del formulario: mandarla no cambia nada.
2. Una corrección no edita ni borra: es otra marca con `corrigeA`, `autor` y `motivo`.
3. `hash` es el **SHA-256 del documento canónico v1** del registro, no una forma
   propia de la interfaz. La especificación es del ledger aprobado
   (`feat/punch-ledger`, commit `a68f39e`):
   [`src/PunchCanonicalizer.php`](https://github.com/Ixaya/openclockin/blob/a68f39e/src/PunchCanonicalizer.php)
   y [`docs/EVIDENCE.md` §3](https://github.com/Ixaya/openclockin/blob/a68f39e/docs/EVIDENCE.md).
   Nueve campos, claves ordenadas por bytes y sin espacios:

   ```json
   {"canon":"openclockin/punch/v1","kind":"in","occurred_at":"2026-12-13T14:03:07.123456Z","origin":"web","punch_uid":"<uuid v4>","shift_date":"2026-12-13","site_code":"MTY-01","supersedes":null,"worker_code":"EMP-001"}
   ```

   - `canon` es la versión del formato. Si cambia un byte del documento, cambia
     `canon`, y los hashes viejos se siguen verificando con su versión vieja: eso es
     lo que permite recalcularlos años después.
   - `punch_uid` lo genera la aplicación (uuid v4) y **entra** en el hash; es el
     `id` que viaja en `marca=<id>`.
   - `occurred_at` en UTC con **microsegundos** (`…14:03:07.123456Z`), nunca la hora
     del dispositivo.
   - `shift_date` es el día de trabajo en la zona del centro; `site_code` y
     `worker_code` son los **códigos estables** de centro y trabajador (`MTY-01`,
     `EMP-001`), no los uuid de la base.
   - `kind` es uno de `in`, `out`, `meal_start`, `meal_end`, `break_start`,
     `break_end` — los seis tipos de arriba con el nombre que usa el ledger.
   - `supersedes` es el `punch_uid` de la marca corregida, o `null`.
   - Determinismo: sin floats, sin nada que dependa de la base (`id`, `worker_id`,
     `site_id`, `created_at`, número de transacción), todo lo no ASCII escapado
     (`\u00f3`) y el texto **sin normalizar** a NFC — normalizar ataría el hash a la
     extensión `ext-intl` del servidor que lo recalcule.
   - El motivo de una corrección **no** entra en este hash: va en su propio
     documento, `openclockin/correction/v1` (`supersedes_hash` es el eslabón con lo
     corregido).

   El hash lo calcula el libro al escribir (`Ledger::appendPunch()`). En la interfaz queda
   una copia de referencia del documento en `server/utils/dominio.ts` (`registroCanonico()`)
   y `tests/canonico.test.mjs` la ancla a un vector fijo del libro: el hex esperado está
   escrito en la prueba, no calculado a partir de la copia.
4. Si el PSC no responde: la marca se guarda con `sello.estado = 'en_cola'`. La interfaz
   sólo dice «Sellada» con `estado = 'sellada'`.

### `POST /t/<centro>/identificar`

`_csrf` + `pin` (4 dígitos) o `tarjeta` (UID del lector). Identifica **sólo** dentro de
ese centro. 5 fallos por IP y centro bloquean 5 minutos. La identificación dura 2
minutos (`oci_terminal_<centro>`), no deja sesión abierta, y una sesión web en el mismo
navegador no sirve en el terminal.

**Estado medido (15-dic-2026): el API todavía no sirve estas dos rutas.** La pantalla del
terminal las reenvía y, al recibir `404`, lo dice y no identifica a nadie. Está en «Lo que
falta» al final de este documento.

### `POST /entrar`, `POST /salir`, `POST /t/<centro>/salir`

Entrada con `codigo` + `contrasena` del API y cierre. `POST /salir` y `/t/<centro>/salir`
exigen CSRF. La cookie de sesión la emite el API (`oci_sesion`, `HttpOnly`, `SameSite=Lax`)
y la interfaz se limita a reenviarla.

## El portal administrativo (rutas de esta interfaz)

Las tres pantallas del panel consumen dos rutas **de esta interfaz** —`/api/admin/portal` y
`/api/admin/informe`— que reenvían al API de PHP y devuelven lo que él conteste. La forma de
debajo es la del API (`docs/HTTP-API.md`, «Portal administrativo»); aquí no se recalcula nada.

```ts
// GET /api/admin/portal?dia=AAAA-MM-DD&centro=<code>  →  { portal } | { error }
interface PortalApi {
  servidor: { ahoraUtc: string; zona: string; dia: string }
  dia: string
  centro: { id: string; nombre: string; token: string } | null
  sellado: { activo: boolean }
  trabajadores: Array<{
    codigo: string; nombre: string; activo: boolean
    estado: 'en_turno' | 'sin_turno'
    entrada: string | null      // HH:MM del centro
    salida: string | null       // HH:MM del centro
    enCurso: boolean
    ultima: UltimaMarca | null
    marcas: MarcaPortal[]       // las del día, en orden, con su sello
  }>
  totales: { trabajadores: number; enTurno: number; sinTurno: number; marcas: number }
}

// GET /api/admin/informe?desde&hasta[&periodo&centro&trabajador]  →  { informe } | { error }
interface InformeApi {
  periodo: { desde: string; hasta: string; preset: string; zona: string }
  trabajadores: Array<{ codigo: string; nombre: string; hhmm: string; horas: string
                        dias: DiaInforme[]; incidencias: number; … }>
  totales: { trabajadores: number; dias: number; incidencias: number; segundos: number }
  incidencias_etiqueta: Record<string, string>   // las etiquetas las publica el informe
}

// GET /admin/informe.csv?desde&hasta  →  el CSV del API, tal cual (UTF-8 con BOM, «;», coma)
```

**La identidad es del navegador, no del servidor.** El panel y el portal del empleado exigen
sesión: `/admin…` la pide con rol de supervisor o administración y `/mis-marcas` pide la sesión
de esa persona. La interfaz **reenvía la cookie de quien mira** y es el API quien decide
(`401` sin sesión, `403` si el rol no alcanza); no hay ninguna cuenta de servicio en esta capa.
La puerta de página está en `server/middleware/puerta.ts`: sin sesión, `303` a
`/entrar?destino=<pantalla>`; con un rol que no lee el portal, `403`.

Las cuentas del demo (una de administración y una de trabajador, con su contraseña) se
escriben en `/entrar` para entrar en un clic: `GET /api/demo` las sirve desde
`server/utils/demo-cuentas.ts`, y entrar sigue siendo `POST /entrar` con la cookie del API.

**Lo que la interfaz no hace con estas rutas:** ni sumar horas, ni decidir el día, ni completar
los días sin marca, ni traducir `en_cola` a «Sellada». `enCurso`, `hhmm` y `estado` del sello
viajan ya decididos por el API.

## Lo que falta decidir con `backend-dev`

La forma canónica del hash **ya no está pendiente**: es la v1 del libro (§Reglas.3,
`feat/punch-ledger` en `a68f39e`). Lo que sigue abierto entre esta interfaz y el API:

- **Terminal por PIN**: el contrato lo pide (§`POST /t/<centro>/identificar` y
  `/t/<centro>/fichar`) y el API todavía no lo sirve. La pantalla del terminal reenvía el
  formulario y, mientras el API conteste `404`, dice que no hay identificación disponible y
  no identifica a nadie: esta capa no conoce PINs ni personas.
- **Autorización**: el rol (trabajador / supervisor / administrador) lo pone el API y lo
  relee de la base en cada petición; la interfaz no decide a qué tiene derecho nadie.
- **Periodo**: el API sirve las últimas 40 marcas del trabajador. El filtro por fechas y la
  paginación son suyos.
- **Cola de sellado**: el API devuelve hoy `sellado.activo = false` e `intentos = 0` porque
  no hay transporte al PSC. El refrendo (A.4.2.f) y el reintento real son de otra pieza; la
  interfaz sólo refleja `sellada` / `en_cola`.
- **`openclockin.org` / PSC**: fuera de esta tarjeta. Sin un PSC contratado no se emite
  constancia de tiempo. OpenClockIn entrega el mecanismo: pide el sello a tu PSC y lo
  verifica. El contrato con el PSC es de cada centro de trabajo.
