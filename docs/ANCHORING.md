# Anclaje público: evidencia adicional, nunca una constancia

Diseño y operación del anclaje público —OpenTimestamps y registros de transparencia— tal como lo
hace este código (`src/Anchor/`, migración `0008_public_anchor`, `bin/anchor-upgrade`,
`bin/verify-anchor`, la pantalla `/admin/anclaje`). Si el documento y el código algún día dicen
cosas distintas, manda el código y este documento se corrige.

> **Lo primero, porque es lo que se confunde.** Un anclaje público **no es una constancia
> NOM-151**. Acredita que un documento existía en un instante y que no ha cambiado desde
> entonces —igual que un sello de tiempo— pero no lo emite un prestador de servicios de
> certificación acreditado por la Secretaría de Economía. Sirve como **evidencia adicional** y
> como opción para quien no contrate un PSC, y siempre se presenta diciendo qué nivel de prueba
> tiene. Ninguna pantalla ni ningún recibo de este producto lo llama «certificado», «cumplimiento»
> ni «constancia».

## 1 · Los cuatro niveles, y que no se mezclan

| Nivel | Qué lo produce | Cómo se presenta |
|---|---|---|
| `psc_nom151` | token RFC 3161 de un PSC acreditado (producción) | «constancia de conservación NOM-151» |
| `public_anchor` | huella anclada en una cadena pública o un registro abierto | «anclaje público: acredita existencia desde …; **no** es una constancia NOM-151» |
| `self_signed` | sello propio de la instancia con la clave del cliente | «sello propio; no acredita tercero independiente» |
| `test` | TSA o registro de pruebas | «sello de pruebas» |

El nivel **no** es un campo libre: lo declara la implementación del proveedor
(`SealingProvider::level()`) y se copia a la evidencia al emitirla
(`seal.level`, `anchor.level`). Un recibo se lee años después, cuando la configuración ya cambió,
así que el nivel viaja con la prueba. Las dos bases de datos que lo sostienen:

* `seal.level` sólo admite `psc_nom151`, `self_signed` o `test`; un token RFC 3161 **nunca** puede
  nacer con nivel de anclaje (`seal_level_is_not_an_anchor`).
* `anchor.level` sólo admite `public_anchor` (`anchor_level_is_public`).

Los textos de cada nivel viven en `SealLevel::STATEMENTS` y la nota que acompaña a la prueba
dentro del recibo, en `SealLevel::RECEIPT_NOTE`. Los redactó `compliance` (tarjeta `t_e5b85244`) y
**están pendientes de la revisión del abogado**, que se pide con identificador (`RL-NIV-…`) desde
la entrega `openclockin-legal-v1.2-niveles-2026-12-22` de `compliance`. `SealLevel::PENDING_REVIEW` está
vacía porque **no falta ningún texto por escribir**, no porque estén validados. La frase «no es una
constancia NOM-151» es un requisito de producto y no se puede quitar de la presentación del
anclaje.

## 2 · La misma interfaz que el conectador RFC 3161

`OpenTimestampsProvider` y `TransparencyLogProvider` implementan **`SealingProvider`**, la misma
interfaz que `SealClient`. Lo que cambia no es la interfaz, es lo que devuelven:

* `SealClient` devuelve `SealOutcome::sealed()` con un `SealRecord` → tabla `seal`;
* los anclajes devuelven `SealOutcome::anchored()` con un `AnchorProof` → tabla `anchor`.

`kind()` dice de qué tipo es el proveedor (`rfc3161`, `opentimestamps`, `transparency_log`) y
`level()` qué nivel produce. Las dos cosas salen de la implementación; la fila del registro no las
puede declarar, y la base lo refuerza: un anclaje público no puede tener `psc_code`, `legal_name`
ni `dof_accredited_on`, y un PSC los tiene obligatoriamente.

**Un activo por tipo, no por instancia.** El índice `sealing_provider_one_active_per_kind` permite
tener a la vez el PSC y un anclaje —eso es la defensa en profundidad— y nunca dos del mismo tipo.

## 3 · Sólo la huella

Lo que se manda a un calendario o a un registro son los **32 bytes del SHA-256 del documento
canónico** de la marca. Nada más:

* no viaja el contenido del documento, ni el nombre, ni el código de trabajador, ni el centro;
* el formato `.ots` no tiene hueco para esas cosas (la prueba es una cadena de hashes desde la
  huella hasta un bloque); y
* la base comprueba lo que sí puede comprobar: `anchor.digest` tiene que ser el `record_hash` de
  la marca (`anchor_verify_proof`), y `anchor.proof_sha256` su sha256.

Las pruebas de la suite comprueban sobre los **bytes** de una prueba real que dentro no están ni el
código de trabajador, ni la fecha, ni el uid de la marca (`OtsProofTest`, `PublicAnchorTest`).

Y el registro público **es irreversible**: lo que se publica no se puede borrar ni despublicar. Por
eso activar un anclaje exige que una persona escriba la palabra `PUBLICAR` en una pantalla que lo
advierte (`/admin/anclaje`) o en la línea de órdenes
(`bin/seal-provider --activate-anchor=<code> --confirm=PUBLICAR`). El producto nunca activa un
anclaje por su cuenta: el alta nunca deja `active`, y sólo esa ruta lo pone.

## 4 · Los dos proveedores

### OpenTimestamps (Bitcoin)

`POST <calendar>/digest` con la huella; el calendario devuelve un árbol de operaciones que se pega
a la prueba (`OtsProof::mergeResponse`). Mientras no haya bloque la prueba queda **pendiente**, y
eso es lo que dice: *el calendario aceptó la huella y todavía no hay bloque*, que acredita que se
pidió el anclaje y nada más.

`bin/anchor-upgrade` pregunta a los calendarios por los compromisos pendientes
(`GET <calendar>/timestamp/<hex>`), pega lo que traigan y, cuando aparece una atestación de bloque,
**trae la cabecera del bloque** y la guarda con la prueba (`anchor.headers`). Eso es lo único que
sale a la red después de anclar, y sólo para mejorar una prueba: verificar no sale a ningún sitio.

El formato `.ots` está implementado entero en `src/Anchor/OtsProof.php`, sin dependencias nuevas:
cabecera, árbol de operaciones (`append`, `prepend`, `sha256`, `sha1`, `ripemd160`, `reverse`,
`hexlify`) y atestaciones (calendario pendiente y bloque de Bitcoin). El cliente oficial `ots`
sirve como **testigo independiente**, no como motor: la prueba que genera este producto la lee él
(`ots info`) y la verifica (`ots verify`).

### Registro de transparencia (HTTP)

`POST <endpoint>/add` con `{"leaf": "<hex>"}` y respuesta
`{index, size, leaf_hash, root, path, signed_at}`. El árbol es el de RFC 6962 §2.1 —hojas
`SHA-256(0x00‖dato)`, nodos `SHA-256(0x01‖izq‖der)`— y la prueba de inclusión se recalcula desde la
hoja. La prueba que se guarda es un JSON canónico con el índice, el tamaño, la hoja, la raíz y el
camino; se verifica sin red y sin base.

El contrato es el mínimo necesario porque no hay un estándar universal para «anclar un hash
suelto»: los registros publicados (Rekor, los de CT) anclan artefactos con su propia forma. Lo que
sí es estándar es el árbol, y es lo que se implementa.

## 5 · Verificación offline

`bin/verify-anchor <prueba> --digest=<sha256> [--headers=<json>] [--json]`, y la misma lógica
dentro del recibo (`ChainVerifier::verifyDocument`, que no toca `Db` ni la red). Cuatro estados:

| Estado | Cuándo | Código de salida |
|---|---|---|
| `confirmed` | hay bloque y su cabecera cuadra: raíz de merkle **y** prueba de trabajo | 0 |
| `pending` | el calendario aceptó y no hay bloque | 0 |
| `unverified` | falta la cabecera del bloque: no se afirma nada | 2 |
| `failed` | la prueba no se sostiene (otra huella, otro camino, otra raíz) | 1 |

Lo que **no** se puede afirmar y por eso no se dice: que exista la cadena entera de cabeceras hasta
el bloque génesis (eso es un nodo SPV completo). La cabecera viaja en el paquete de evidencia, se
comprueba contra sí misma y de dónde salió queda escrito en el detalle del anclaje. Quien quiera
más, que la verifique con su propio nodo: el `.ots` es el mismo.

En el recibo, un anclaje `unverified` deja el veredicto en «sin verificar» (exit 2). Nunca se
degrada a «verificado».

## 6 · Encadenable: una marca, varias pruebas

`anchor` admite una fila por proveedor y marca (`anchor_one_per_provider`), y el recibo lista la
última de cada una. Una marca con PSC y anclaje enseña las dos pruebas, cada una con su nivel:

```
"seal":    { "level": "test", "token": "…", "gen_time": "…",
             "statement": "Sello de pruebas: … no debe usarse como prueba" }
"anchors": [ { "level": "public_anchor", "kind": "opentimestamps", "state": "pending",
               "note": "Esta prueba lleva sólo la huella SHA-256 …",
               "proof": "…", "statement": "Anclaje público: … no es una constancia NOM-151" } ]
```

El sello viaja con su nivel **y con su frase** (`seal.statement`), tomada del mismo catálogo
`SealLevel::STATEMENTS` que la del anclaje: un recibo leído tres años después tiene que decir qué
significa `psc_nom151`, no sólo el código. El campo es aditivo: un recibo emitido antes de que
existiera se verifica igual y `bin/verify-receipt` recupera la frase de su nivel. La nota
(`note`) es sólo del anclaje: habla de la prueba `.ots` y de qué significa «pendiente de bloque»,
y bajo un token de PSC sería falsa.

Mejorar una prueba **no borra** la anterior: se inserta una fila nueva con `upgrades_uid` apuntando
a ella. La pendiente se queda, porque su fecha dice cuándo se pidió el anclaje.

## 7 · Operación

```sh
# alta (nunca queda activo) y activación con la palabra, en la línea de órdenes
php bin/seal-provider --add=var/ots.json
php bin/seal-provider --activate-anchor=opentimestamps-pool --confirm=PUBLICAR

# una pasada de la cola: ancla las marcas que falten
php bin/seal-worker

# mejorar las pruebas pendientes (una vez por hora; el calendario agrega y el bloque llega a su ritmo)
php bin/anchor-upgrade

# verificar una prueba sin base y sin red
php bin/verify-anchor var/marca.ots --digest=<sha256> --headers=var/cabeceras.json
```

`/salud` sigue publicando el proveedor activo del PSC; `AnchorStore::summary()` da las marcas con
prueba, cuántas están confirmadas y cuántas esperan bloque. El panel, en `/admin/anclaje`, dice lo
mismo y exige la confirmación por escrito para activar.

## 8 · Lo que queda pendiente, dicho

* **PSC real**: sigue sin contratarse. Los ensayos de PSC usan una TSA local de pruebas y el nivel
  lo dice (`test`). Un anclaje público no sustituye a ese contrato, y este documento no lo sugiere.
* **Textos**: escritos y aplicados en `SealLevel`; falta la **revisión del abogado** (preguntas
  `RL-NIV-…` en la entrega de `compliance`). Ningún texto de este producto está validado por un
  abogado, y este documento no lo sugiere.
* **Varios calendarios por proveedor**: la implementación sabe fundir pruebas de varios calendarios
  (`OtsProof::merge`), pero el registro guarda un endpoint por fila y sólo hay un anclaje activo por
  tipo. Si se quiere redundancia de calendarios, es una decisión de producto (una fila por
  calendario o una lista en la fila), no un cambio escondido.
* **Panel para el PSC**: la elección de proveedor de sellado sigue en la línea de órdenes; la
  pantalla es de la tarjeta `t_16850686` (frontend).
