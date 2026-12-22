# Cadena de evidencia del fichaje

Documento de diseño del registro. Lo que aquí se escribe es lo que el código hace; si
alguna vez difieren, manda este documento y el código está mal.

> **Alcance.** Esta pieza deja el modelo de datos y la garantía de inmutabilidad. El sello lo
> emite el PSC a través de `src/Seal/` y la cola `seal_job` (ver `docs/SEALING.md`); lo que
> aquí se describe es qué se guarda y cómo se comprueba. Y **no** hay PSC contratado: los
> tokens de `fixtures/local-tsa/` los genera una TSA local de pruebas y no valen como
> constancia.

## 1 · La regla que manda

Una corrección **no borra ni edita una marca: crea otra marca**.

Si una marca se pudiera editar en sitio, la evidencia no valdría nada: no habría forma de
distinguir la marca que se hizo de la marca que alguien dejó escrita después. Por eso:

- `punch` es *append-only*: la base rechaza `UPDATE`, `DELETE` y `TRUNCATE` con un error
  explícito (SQLSTATE `42501`, mensaje `append-only: …`), y lo rechaza también para el
  dueño de la tabla y para el superusuario, porque es un trigger y no un permiso. El
  `TRUNCATE` tiene un matiz medido que conviene saber: en una tabla a la que apunta alguna
  clave foránea, PostgreSQL resuelve la dependencia **antes** de llegar al trigger y
  devuelve `0A000` (`cannot truncate a table referenced in a foreign key constraint`); con
  `CASCADE` la dependencia queda resuelta, el trigger se dispara y el error es `42501`. Las
  dos cosas impiden truncar —sólo cambia el código y el texto— y así queda fijado en los
  tests: `punch` y `seal` dan `0A000` sin `CASCADE`, y `42501` con él; `punch_correction`,
  `seal_refresh` y `evidence_bundle`, a las que no apunta nadie, dan `42501` directamente.
- Corregir es un `INSERT` de una marca nueva con `supersedes_uid` apuntando a la anterior,
  más una fila en `punch_correction` con autor, motivo y el hash de lo corregido.
- «Marca corregida» **no** es una columna que se actualiza: es estado derivado, y se lee en
  la vista `punch_status` (`is_corrected`, `superseded_by_uid`). Escribirlo en la fila
  original habría exigido un `UPDATE`, que es justo lo que no se permite.

`punch_correction` también es append-only, y sólo admite **una corrección por marca**: la
cadena es lineal (marca → corrección → corrección), sin ramas. Una segunda corrección de la
misma marca se rechaza; se corrige el último eslabón.

## 2 · Qué guarda cada marca

| Campo | Para qué |
|---|---|
| `uid` | Identificador de la marca, **generado por la aplicación** (uuid v4). No es una secuencia: entra en el hash, así que no puede depender de la base. |
| `occurred_at` | Instante del servidor, en UTC, con microsegundos. La hora del dispositivo nunca decide. Entra en el hash, y la base comprueba que la columna y el documento digan el mismo instante al sexto decimal (migración `0003`), venga el `INSERT` de donde venga. |
| `origin` | `web`, `terminal` o `api`. |
| `shift_date` | Día de trabajo; entra en el hash, por eso es columna propia y no se deduce del turno. |
| `canonical` | El documento canónico **exacto** que se hasheó, en texto. |
| `record_hash` | SHA-256 del documento canónico. |
| `seal` | La constancia (token CMS RFC 3161) vive en la tabla `seal`, una por marca; los refrendos en `seal_refresh`. |

Guardar el documento y el hash juntos no es redundancia: permite comprobar en la propia base
que `record_hash = sha256(canonical)` (trigger de la migración `0002`), sin ejecutar código
de la aplicación, y permite que dentro de diez años cualquiera pueda rehacer el cálculo sin
adivinar qué se serializó.

## 3 · Canonicalización determinista

El documento de una marca es este objeto JSON, serializado así:

```json
{"canon":"openclockin/punch/v1","kind":"in","occurred_at":"2026-12-13T14:03:07.123456Z","origin":"web","punch_uid":"3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f","shift_date":"2026-12-13","site_code":"MTY-01","supersedes":null,"worker_code":"EMP-001"}
```

Reglas, todas obligatorias:

1. **Claves ordenadas** por bytes ascendentes en todos los niveles.
2. **Sin espacios** ni saltos de línea.
3. **Todo lo no ASCII escapado** (`\u00f3`): los bytes no dependen del codificador ni de la
   plataforma.
4. **Sin floats**: un número con coma flotante serializado de otra forma produce otro hash,
   así que se rechazan (`CanonicalJson` lanza excepción).
5. **Sin datos de la base**: nada de `id`, `worker_id`, `site_id`, `created_at` ni número de
   transacción. Lo que identifica a la persona es `worker_code`, y al centro, `site_code`.
   Por eso **el mismo registro hashea igual en dos bases distintas**.
6. **Versión explícita** (`canon`): si algún día cambia el formato, cambia el valor de
   `canon`, y los hashes viejos se siguen verificando con la versión vieja. Ese es el
   mecanismo que permite recalcularlos años después.

La corrección tiene su propio documento:

```json
{"author":"supervisor@ixaya.com","canon":"openclockin/correction/v1","corrected_at":"2026-12-13T15:00:00.000000Z","correction_uid":"…","reason":"Llegó 14:03 y marcó hasta 14:05","replaces_punch_uid":"…","supersedes_hash":"<sha256 de la marca corregida>","supersedes_punch_uid":"…"}
```

`supersedes_hash` es el eslabón: la corrección se compromete con el hash de lo que corrigió.
Si alguien reconstruyera la marca original, la corrección dejaría de cuadrar.

**Limitación conocida y deliberada:** el texto del motivo no se normaliza a NFC. Se guarda
tal como lo escribió el autor y se escapa el no ASCII, de modo que los bytes son estables,
pero dos escrituras distintas del mismo texto (con distinta composición Unicode) darían
hashes distintos. Normalizar requeriría `ext-intl`, y entonces el hash dependería de la
extensión instalada en el servidor que recalcula. Se prefiere esto a un verificador que
funciona en un servidor y falla en otro.

## 4 · Sello, refrendo y paquete de evidencia

- `seal` guarda el `TimeStampToken` **tal cual llegó** (A.4.1: sin reescribirlo), con sus
  cinco campos de A.4.2 (versión, OID de política, huella, `serialNumber` y `genTime`) y el
  SHA-256 del token para detectar que nadie lo cambió. De esos campos, los tres que el token
  vuelve a decir por sí mismo —OID de política, `serialNumber` y `genTime`— se **re-derivan
  del token** al verificar y se comparan con las columnas, porque la firma cubre el token y
  no las columnas: sin esa comparación, retocar una columna dejaría la fila mintiendo con
  una firma perfectamente válida.
- La base impone que `seal.message_imprint` **sea** el `punch.record_hash` (A.2.2: al PSC se
  le manda la huella de la marca, y tiene que ser esa).
- `seal_refresh` refrenda (A.4.2.f) el token ya emitido: su `message_imprint` es el SHA-256
  de **ese token**, no el de la marca. Lo impone la base igual que en `seal`.
- `evidence_bundle` registra cada paquete emitido (documento canónico + hash + sello +
  refrendos + correcciones) con su propio SHA-256. Cada descarga queda también inmutable.
- `seal_job` es la **cola** de sellado: qué marca falta por sellar, cuántos intentos lleva y
  cuándo toca el siguiente. Nace con la marca, en su misma transacción, y a diferencia de las
  tablas de evidencia **sí se actualiza** (no lleva los triggers de la `0002`): su inmutable es
  el `seal` que apunta a la marca, no la cola. Se puede vaciar de trabajos sellados sin tocar
  una sola marca. Detalle en `docs/SEALING.md`.

## 5 · Cómo se comprueba

`bin/verify-chain` recorre el registro y comprueba, por cada marca:

1. que el documento guardado sea canónico;
2. que el documento **se reconstruya** desde las columnas de la fila;
3. que su SHA-256 sea el `record_hash` guardado;
4. que el sello comprometa **ese** hash;
5. que el token guardado sea íntegro (`sha256`) y que **openssl** lo valide con
   `openssl ts -verify -token_in -digest <hash>` — es decir, no nos creemos a nosotros
   mismos: la verificación externa la hace una implementación que no escribimos. **Con la
   cadena que se guardó junto al sello**, no con la CA configurada hoy: si la instancia cambió
   de PSC, cada constancia se verifica con la cadena de quien la emitió, y la cadena guardada
   tiene que ser la que se registró (`sello·cadena`, su `sha256`);
6. que la política, el `serialNumber` y el `genTime` de las columnas sean **los que dice el
   token**: se releen del TSTInfo y se comparan uno a uno (`sello·política`, `sello·serial`,
   `sello·genTime`, y lo mismo en cada refrendo). Un token que no se deje leer es también un
   fallo, no un «no sé»;
7. que el refrendo selle el token anterior;
8. que la corrección apunte al hash vigente de la marca que corrige.

Sale con código 1 si algo no cuadra, y `--json` para automatizarlo.

### 5.1 · El recibo, verificado fuera de la base (`bin/verify-receipt`)

`bin/verify-chain` necesita la base: sirve para auditar el libro desde dentro, no para que un
tercero compruebe el papel que tiene en la mano. Para eso está el **recibo**: el paquete que
emite `Ledger::issueEvidenceBundle()` y que sirve `GET /recibos/<punch_uid>`
(`docs/HTTP-API.md`), verificado en otra máquina **sin PostgreSQL y sin red**.

```sh
php bin/verify-receipt recibo-<punch_uid>.json --cafile psc-ca.pem
php bin/verify-receipt recibo-<punch_uid>.json --cafile psc-ca.pem --json   # para automatizar
```

Comprueba, sobre el fichero y con las mismas funciones que la cadena
(`ChainVerifier::verifyDocument()`, `OpensslTimestamp`):

1. el documento canónico del paquete es canónico y su SHA-256 es el `sha256` del recibo;
2. lo que el recibo **muestra** en claro (uid, tipo, origen, instante, día de trabajo, persona
   y centro) es lo que dice ese documento hasheado: sin esto, un paquete podría enseñar las
   09:00 y comprometer un documento de las 12:00;
3. el `message_imprint` del sello es ese hash y el token está íntegro (`sha256`);
4. `openssl ts -verify -token_in -digest <hash>` acepta el token con la CA del PSC;
5. la política, el `serialNumber` y el `genTime` del paquete son los que dice el token;
6. los refrendos sellan el token anterior (A.4.2.f);
7. las correcciones apuntan al hash vigente de la marca y a esa marca;
8. **cada prueba de anclaje público** (`anchors`) ancla la huella del documento, es la que se
   guardó (su `sha256`), declara el nivel `public_anchor` y **se sostiene**: la prueba `.ots` se
   recalcula hasta el bloque y su cabecera, o la prueba de inclusión recalcula la raíz del registro.
   Si falta la cabecera del bloque, el veredicto es `sin verificar`, nunca `verificado`
   (`docs/ANCHORING.md` §5).

Veredictos, y ninguno es «bueno» por defecto:

| Veredicto | Salida | Qué significa |
|---|---|---|
| `verificado` | 0 | todo cuadra y openssl acepta el token con la CA |
| `marca sin constancia` | 0 | el paquete es coherente y no hay ninguna prueba que lo comprometa ante un tercero |
| `sin verificar` | 2 | falta `openssl` o la CA del PSC: **no se afirma nada** del token |
| `falla` | 1 | un byte cambiado, un hash que no sale, un refrendo que sella otra cosa |
| — | 3 | el paquete no se puede leer o el comando se usó mal |

La CA se pasa con `--cafile` (o `OPENCLOCKIN_TSA_CAFILE`) y el binario con `--openssl` (o
`OPENCLOCKIN_OPENSSL`). El comando **no importa `Db`**: no hay por dónde conectar, y por eso
la promesa «sin base de datos» se puede comprobar leyendo el fichero. Hay una prueba que lo
fija (`VerifyReceiptCommandTest`, que además lo ejecuta con `PGPORT=1` y sin `DATABASE_URL`).

El recibo lleva los dos instantes con lo que acredita cada uno (`attests`), porque el sello
prueba existencia **desde `gen_time`** y no que la persona estuviera ahí a la hora marcada
(`V1-INSTALABLE.md` §6.1): `occurred_at` lo protege el libro append-only, no el token.

Hay cuatro cosas que la base **no** puede comprobar sola y se dicen en voz alta:
- que el documento canónico sea, byte a byte, la canonicalización completa de la fila: el
  trigger compara los campos que sabe reproducir en SQL (identidad, tipo, origen, día,
  instante con seis decimales, `supersedes`, trabajador y centro) y el resto —orden de
  claves, escapes y versión `canon`— lo rehace `bin/verify-chain`;
- que los metadatos del sello sean los del token: la base ve bytes, no DER. Los re-deriva el
  verificador (política, serial y `genTime`); `tsa_subject` queda fuera a propósito, porque es
  una etiqueta del firmante y quien la acredita es el certificado que valida openssl;
- que el token comprometa la huella (sólo quien sepa CMS, aquí openssl);
- que el token venga de un PSC acreditado (eso lo da el certificado, y se pasa con
  `OPENCLOCKIN_TSA_CAFILE`).

## 6 · Despliegue

Los triggers protegen también al dueño de la tabla, pero conviene que la aplicación no sea
dueña de nada: el rol de la aplicación debería tener `INSERT`, `SELECT` y `REFERENCES` sobre
`punch`, `punch_correction`, `seal`, `seal_refresh` y `evidence_bundle`, y nada más. Un
`REVOKE` no protege al dueño; el trigger sí, y por eso están los dos.

`seal_job` es la excepción, y no por descuido: es una cola de trabajo, no evidencia, así que
el rol de la aplicación necesita también `UPDATE` sobre ella (el worker mueve estados e
intentos). Lo que no puede tocar es la marca que la cola referencia.
