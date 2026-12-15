# Transporte al PSC y cola de sellado

Diseño y operación de las dos piezas que convierten «una marca guardada» en «una marca con
constancia de tiempo». Lo que aquí se escribe es lo que el código hace (`src/Seal/`,
`bin/seal-worker`, migración `0006_seal_job`); si algún día difieren, manda este documento.

> **Alcance.** Esto entrega el mecanismo: el transporte RFC 3161, la traducción de respuestas
> y la cola con reintentos. **No** hay PSC contratado todavía: la aceptación se hizo con la TSA
> local de pruebas (`fixtures/local-tsa`), y la integración contra un PSC real con entorno de
> pruebas es un paso pendiente, con coste y decisión de negocio. Sin PSC no hay constancia
> válida, y el producto no lo disimula: la marca dice «en cola de sellado».

## 1 · La promesa, en una línea

La marca se guarda **antes** de hablar con nadie. El sello llega después, y si el PSC está
caído, la marca espera en una cola y se sella cuando vuelva: **sin cambiar la marca ni su
hora**. Lo único que cambia cuando llega el token es que aparece una fila en `seal`.

## 2 · Transporte (`src/Seal/`)

| Pieza | Qué hace |
|---|---|
| `TimestampTransport` | Interfaz: entra un `TimeStampReq` en DER, sale un `TimeStampResp` en DER. |
| `HttpTransport` | El camino real: `POST` con `Content-Type: application/timestamp-query` y `Accept: application/timestamp-reply` (RFC 3161 §3.4), con los envoltorios de flujo de PHP (no hace falta `ext-curl`). |
| `FixtureTransport` | TSA local de pruebas: firma de verdad con `openssl ts -reply` y una clave que no se versiona. **No es un PSC.** |
| `PscConfig` | Lee el entorno y se niega a arrancar si la configuración no puede dar constancias válidas. |
| `SealClient` | Pide el sello, comprueba que el token compromete la huella pedida y traduce la respuesta a «sellada / se reintenta / revisión humana». |

Qué se comprueba del token antes de guardarlo, porque un `granted` del PSC no es una garantía
por sí solo:

1. el `messageImprint` del `TSTInfo` es el `record_hash` de la marca (y el algoritmo es SHA-256);
2. el nonce que vuelve es el que se mandó (la respuesta contesta a *esta* petición);
3. si se pidió una política, la del token es ésa;
4. si hay `OPENCLOCKIN_TSA_CAFILE`, `openssl ts -verify` acepta la firma. Si `openssl` no está
   o no hay CA, el token se guarda igual y `bin/verify-chain` dirá «sin verificar»: la
   constancia que el PSC emitió no se tira por no tener la CA a mano.

El token se guarda **tal cual llegó** (A.4.1). No se reescribe, no se re-serializa y no se
registra en ningún log: lo que se sella es la huella de una marca, y el log de un servidor no
es el sitio para la evidencia de nadie.

### Traducción de respuestas

| Respuesta del PSC | Qué hace la cola | Por qué |
|---|---|---|
| `granted` / `grantedWithMods` con token válido | sella | es el caso bueno |
| `granted` sin token | reintenta | el PSC concedió pero no mandó la constancia: no hay nada que guardar |
| `waiting` | reintenta | el PSC pide tiempo |
| `rejection` con `timeNotAvailable`, `systemFailure`, `addInfoNotAvailable` | reintenta | son del momento, no de la petición |
| `rejection` con `badAlg`, `badRequest`, `badDataFormat`, `unacceptedPolicy`, `unacceptedExtension` | **revisión humana** | reintentar la misma petición da el mismo rechazo |
| `revocationWarning` / `revocationNotification` | revisión humana | hay que mirar el certificado antes de seguir sellando |
| token que compromete otra huella, otro nonce u otra política | **revisión humana** | un token así no es la constancia de esta marca |
| respuesta ilegible, HTML de un proxy, 5xx, tiempo agotado, conexión rechazada | reintenta | se arregla fuera |
| 400 / 415 / 422 | **revisión humana** | nuestra petición está mal; reintentarla es ruido |

La regla de producto: **un rechazo del PSC no es un error fatal de la marca.** La marca ya
está en el libro y su hora no se toca. Como mucho, la marca se queda en cola y se dice.

## 3 · La cola (`seal_job`, migración `0006`)

Una fila por marca, creada **en la misma transacción** que la marca (`Ledger::appendPunch`).
Si se creara después, un fallo entre las dos dejaría una marca sin constancia y sin nadie que
se acordara de sellarla: en un libro append-only eso no se arregla a mano.

| Columna | Para qué |
|---|---|
| `state` | `pending` · `sent` (reclamado, en vuelo) · `failed` · `sealed` |
| `attempts` | intentos consumidos; se incrementa **al reclamar**, así que un proceso que muere a mitad también cuenta |
| `next_attempt_at` | cuándo toca el siguiente intento; mientras está en `sent` hace de alquiler del worker |
| `permanent` | el fallo no se arregla reintentando: espera a una persona |
| `last_error` | una línea con el motivo, para `--status` |

`seal_job` **no es evidencia**: se actualiza (a diferencia de `punch` y `seal`, que son
append-only) y se puede vaciar de trabajos ya sellados sin tocar una sola marca.

### Reclamar sin repetir

```sql
WITH due AS (
    SELECT uid FROM seal_job
     WHERE state <> 'sealed' AND NOT permanent AND next_attempt_at <= now()
     ORDER BY next_attempt_at, created_at
     FOR UPDATE SKIP LOCKED
     LIMIT :limite
)
UPDATE seal_job j SET state = 'sent', attempts = attempts + 1, ...
```

Una sola sentencia: dos workers nunca se llevan el mismo trabajo y el que llega tarde no
espera, se lleva otro. El alquiler (`OPENCLOCKIN_SEAL_LEASE`, 120 s por omisión) devuelve a la
cola el trabajo de un proceso que murió a mitad, sin revisor de muertos.

### Ritmo de los reintentos

1 s, 5 s, 30 s, 5 min, 30 min y ahí se queda (`SealQueue::BACKOFF_SECONDS`).

Pasado el tope (`OPENCLOCKIN_SEAL_MAX_ATTEMPTS`, 5 por omisión) **la marca no se abandona**: se
avisa (el worker lo escribe en stderr y `--status` lo cuenta) y se sigue intentando cada media
hora. Una marca sin sello no caduca, y abandonarla sería perder la constancia de un día de
trabajo por una caída larga del PSC. Lo que sí se abandona es lo que no depende del tiempo:
eso queda `permanent` y sale en la lista de revisión humana.

### Sellar dos veces no es un error

Si el proceso muere después de recibir el token y antes de guardarlo, el reintento pide otro y
la `UNIQUE seal_one_per_punch` decide: entra el primero y la cola cierra el trabajo como
sellado. Un choque en ese índice es el cinturón haciendo su trabajo, no un fallo.

## 4 · Operación

```sh
# una pasada sobre lo que ya toca (pensado para cron, cada minuto)
php bin/seal-worker

# como mucho N intentos en esta pasada
php bin/seal-worker --limit=50

# qué falta, qué edad tiene lo más viejo, últimos errores (no habla con el PSC)
php bin/seal-worker --status
```

Códigos de salida: `0` bien (haya sellado o no: una marca en cola no es un error del
proceso), `2` configuración inservible (por ejemplo, transporte de pruebas en producción),
`1` error inesperado.

`--status` es la métrica que se mira cuando algo huele raro:

```
cola de sellado
  por sellar        12 (en vuelo ahora: 0)
  fallidos          10
  revisión humana   2
  selladas          340
  tope alcanzado    0 (de 5 intentos)
  sin trabajo       0 marcas sin constancia y sin cola
  más antigua       2026-12-15T00:31:02.123456Z (hace 4 min)
últimos errores:
  - 8b13876a-… · intento 1 · vuelve 2026-12-15T00:36:02Z · no se pudo hablar con el PSC (…): Connection refused
```

Dos números que no deberían subir: **revisión humana** (configuración que el PSC no acepta) y
**sin trabajo** (marcas que llegaron al libro sin pasar por la cola; con `Ledger` siempre es 0).

### Objetivo de servicio

Con el PSC arriba, **p95 < 60 s** entre la marca y el sello. Se consigue con el temporizador
cada minuto y el primer reintento a 1 s; una cola más lenta degrada la evidencia aunque el
token sea válido, porque el sello sólo prueba existencia desde su `genTime` y no que la persona
estuviera ahí a la hora marcada (§6.1 de `V1-INSTALABLE.md`).

### Variables de entorno

| Variable | Por omisión | Qué hace |
|---|---|---|
| `OPENCLOCKIN_PSC_URL` | — | URL del PSC. Sin ella, el transporte es la TSA local. |
| `OPENCLOCKIN_PSC_POLICY_OID` | — | política que se pide (`reqPolicy`). Si se pide, el token tiene que traerla. |
| `OPENCLOCKIN_PSC_TRANSPORT` | `auto` | `auto` (http si hay URL) · `http` · `fixture` |
| `OPENCLOCKIN_PSC_FIXTURE_DIR` | `fixtures/local-tsa` | directorio de la TSA local de pruebas |
| `OPENCLOCKIN_PSC_TIMEOUT` | `10` | segundos de espera contra el PSC (1–120) |
| `OPENCLOCKIN_PSC_CAFILE` | — | CA para verificar el **TLS** del PSC |
| `OPENCLOCKIN_TSA_CAFILE` | — | CA para verificar la **firma del token** (`openssl ts -verify`) |
| `OPENCLOCKIN_SEAL_MAX_ATTEMPTS` | `5` | intentos tras los que se avisa (no se abandona) |
| `OPENCLOCKIN_SEAL_BATCH` | `20` | trabajos reclamados por lote |
| `OPENCLOCKIN_SEAL_LEASE` | `120` | segundos de alquiler antes de devolver un trabajo en vuelo |
| `APP_ENV` | `development` | `production` prohíbe el transporte de pruebas y exige HTTPS |

### El transporte de pruebas no se puede usar en producción

Con `APP_ENV=production` y el transporte de fixtures, `bin/seal-worker` **no arranca** (sale con
2) y lo dice con claridad. Los tokens de la TSA local los firma un certificado autofirmado: no
acreditan nada ante nadie, y guardarlos como constancia sería mentir en la base. En producción
también se exige `https://` en la URL del PSC: la huella de las marcas no viaja en claro.

### Para probarlo a mano en desarrollo

```sh
scripts/make-local-tsa.sh var/local-tsa          # TSA local de pruebas (no se versiona)
export OPENCLOCKIN_PSC_TRANSPORT=fixture
export OPENCLOCKIN_PSC_FIXTURE_DIR=$PWD/var/local-tsa
export OPENCLOCKIN_PSC_POLICY_OID=1.2.3.4.1
export OPENCLOCKIN_TSA_CAFILE=$PWD/var/local-tsa/tsa.crt
php bin/seal-worker
php bin/verify-chain
```

## 5 · Lo que queda pendiente (y se dice)

- **PSC real**: la aceptación contra un prestador con entorno de pruebas exige contrato; es
  gasto y decisión de negocio. Aquí se probó con la TSA local, que es la misma estructura y la
  misma firma, pero no la misma autoridad.
- **Refrendo programado (A.4.2.f)**: fuera de la v1 por decisión del PO. La tabla
  `seal_refresh` y el refrendo de un token ya emitido están soportados por el libro; lo que no
  hay es temporizador.
- **Concurrencia probada con procesos**: dos workers en paralelo sobre 50 marcas (50 constancias,
  50 `serialNumber` distintos) es parte de la suite, no una promesa.
