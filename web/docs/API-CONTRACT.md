# Contrato que consume la interfaz de fichaje

Lo que la interfaz necesita del servidor. Aquí está implementado como **adaptador de
referencia** en Nitro (`server/`), en memoria. La versión de producto es PHP 8.2 +
PostgreSQL (`feat/punch-ledger`); esta lista es la que tiene que cumplir para que la
pantalla funcione sin tocarla.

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
  hash: string                // SHA-256 hex del registro canónico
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

- Cabecera `x-hora-del-servidor: <ISO>` en **todas** las respuestas (la pone
  `server/middleware/reloj.ts`). Es la prueba de que la hora que se pinta es del servidor.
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

1. La hora la pone el servidor (`new Date()` en el adaptador; `now()` de PostgreSQL en
   producción). Nunca llega del formulario.
2. Una corrección no edita ni borra: es otra marca con `corrigeA`, `autor` y `motivo`.
3. `hash = SHA-256` del registro canónico: JSON con claves ordenadas y sin nada que
   dependa de la base (`centro`, `origen`, `servidor_utc`, `tipo`, `trabajador`, y
   `corrige_a`+`motivo` si es corrección).
4. Si el PSC no responde: la marca se guarda con `sello.estado = 'en_cola'`. La interfaz
   sólo dice «Sellada» con `estado = 'sellada'`.

### `POST /t/<centro>/identificar`

`_csrf` + `pin` (4 dígitos) o `tarjeta` (UID del lector). Identifica **sólo** dentro de
ese centro. 5 fallos por IP y centro bloquean 5 minutos. La identificación dura 2
minutos (`oci_terminal_<centro>`), no deja sesión abierta, y una sesión web en el mismo
navegador no sirve en el terminal.

### `POST /entrar`, `POST /salir`, `POST /t/<centro>/salir`

Selector de demostración y cierre. `POST /salir` y `/t/<centro>/salir` exigen CSRF.

## Lo que falta decidir con `backend-dev`

- **Forma canónica del hash**: aquí es un JSON con claves ordenadas. La tarjeta
  `feat/punch-ledger` fija la definitiva; si cambia, sólo cambia `registroCanonico()`.
- **Autorización**: este adaptador confía en la cookie de sesión. En producción el rol
  (trabajador / supervisor / administrador) lo pone el backend PHP.
- **Periodo**: aquí se sirven las últimas 40 marcas. El filtro por fechas y la paginación
  son del backend.
- **Cola de sellado**: aquí es síncrona y simulada. El refrendo (A.4.2.f) y el reintento
  real son del backend.
- **`openclockin.org` / PSC**: fuera de esta tarjeta; sin PSC contratado no hay
  constancia válida y la interfaz lo dice en la confirmación.
