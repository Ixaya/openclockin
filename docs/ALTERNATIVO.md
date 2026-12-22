# Registro alternativo (STPS)

**Requisito**: *Disposiciones de carácter general que determinan el ámbito de aplicación y excepción del
Registro Electrónico de la Jornada Laboral* (DOF 16/12/2026), **Disposición Séptima, fracción VI**:
mecanismos de registro alternativo ante fallas de conectividad, cortes de energía, imposibilidad de la
persona o cualquier incidencia, que se incorporen al sistema al restablecerse las condiciones
**preservando integridad, trazabilidad y la fecha y hora originales**.

> No es NOM-151. Aquí no se emite ninguna constancia: se captura una marca cuando no hay red y se
> incorpora al libro append-only, que es lo que después puede sellarse como cualquier otra.

## Qué hay

| Pieza | Dónde | Qué hace |
|---|---|---|
| Cola del terminal | `web/app/utils/alternativa.ts` | Guarda la marca en el almacenamiento del aparato con la hora del último reloj de referencia sincronizado; la firma con HMAC-SHA256. La referencia también se guarda, así que sobrevive a un corte de energía. |
| Bandeja | `db/migrations/0009_alternativo.up.sql` | `alternative_event`: una fila por evento (`event_uid` = uid de la marca), append-only, con la hora original, la de captura, el desvío y la de incorporación. |
| Incorporación | `src/Alternativa.php` | Valida firma y datos, y escribe la marca por `Ledger::appendPunch()` con su `occurred_at` original. |
| Endpoint del kiosko | `POST /api/alternativos` | Exige `X-Terminal-Token` y firma por evento; idempotente por `event_uid`. |
| Fichero de contingencia | `bin/import-alternativas` | Importa JSON o CSV firmado para centros sin terminal propio; misma idempotencia. |
| Pantalla | `GET /admin/alternativas`, `/marcas` | Distingue una marca alterna de una en línea y muestra el desvío. |
| Documento STPS | `GET /registro.csv`, `GET /registro.json` | La Disposición Cuarta con `origen_registro` (`en_linea` / `alternativo`), desvío y hora de incorporación. |

## Configuración

```sh
# Clave con la que se firman y verifican los eventos (obligatoria para capturar).
OPENCLOCKIN_ALTERNATIVE_KEY=<secreto largo>

# Token que autoriza al terminal a entregar su cola por HTTP.
OPENCLOCKIN_ALTERNATIVE_TOKEN=<secreto largo>

# Datos del patrón para el documento de la Disposición Cuarta (opcionales; no se inventan).
OPENCLOCKIN_PATRON_NOMBRE=
OPENCLOCKIN_PATRON_RFC=
OPENCLOCKIN_PATRON_REGISTRO=
```

Sin `OPENCLOCKIN_ALTERNATIVE_KEY` no se captura ni se importa nada: el endpoint contesta `503 sin_clave`
y el importador se niega. La clave no se inventa en el servidor porque su función es probar que el
contenido no se tocó desde el terminal.

## Cómo se captura sin red

1. El terminal sincroniza una vez con `GET /api/estado` y guarda, en su propio almacén,
   `servidor.ahoraUtc` **y la hora de pared del aparato en ese mismo instante**
   (`openclockin.alternativa.referencia.v1`).
2. Al fichar sin red, `ColaAlternativa::capturar()` calcula el instante como
   **referencia + tiempo transcurrido**, no con la hora de pared del aparato.
3. Si el reloj de pared está desviado, `clock_offset_seconds` lo declara (positivo = adelantado).
   La hora de la marca sigue siendo la de la referencia.
4. Si el terminal **nunca** tuvo referencia (arrancó sin red y jamás habló con el servidor),
   **no se captura**: `SinReferenciaDeTiempo`. No se inventa la hora.
5. El evento se firma y se guarda en el almacén local. Un envío fallido no borra nada.

## Cortes de energía y reinicios

Al arrancar, el terminal llama a `RelojDeReferencia::rehidratar()`, que recupera del almacén la
última referencia y la hora de pared que tenía el aparato al sincronizarse. Desde ese momento
**se puede seguir fichando sin red**, y el tiempo transcurrido se mide así:

```
occurred_at = referencia + (pared_ahora − pared_al_sincronizar)
```

El contador monótono (`performance.now`) vuelve a cero con el aparato, así que después de un corte
no sirve; la hora de pared es lo único que queda. Con ella se descuenta el desvío que el aparato ya
tenía al sincronizarse, que es el que se declara en `clock_offset_seconds`: no se recalcula ni se
inventa un desvío nuevo. `RelojDeReferencia::fuente` dice de dónde viene la referencia viva
(`sincronizacion` o `almacen`) para que la pantalla pueda avisarlo.

Límites declarados, y por qué son aceptables:

- Tras un corte, la hora de la marca depende de que la hora de pared del aparato no se mueva
  mientras está apagado o encendido sin red. Si alguien la mueve, el error entra en la marca y el
  desvío declarado es el conocido en la última sincronización. Por eso el terminal debe tener su
  hora puesta (NTP) y sincronizar con el servidor en cuanto vuelve la red.
- Las marcas capturadas antes del corte no se tocan: siguen en la cola con su hora y su firma.
- Una referencia guardada ilegible no se usa: `rehidratar()` devuelve `false` y el terminal vuelve a
  necesitar una sincronización. Mejor no fichar que inventar la hora.

## Cómo se incorpora

`POST /api/alternativos` (o `bin/import-alternativas`) valida la firma de cada evento, y por cada uno:

1. Toma un cerrojo por `event_uid` y comprueba si ya está en la bandeja. Si está, cuenta **duplicada**:
   no se crea otra marca.
2. Comprueba persona y centro activos y calcula el día de trabajo con la zona del centro en PostgreSQL.
3. Inserta la bandeja y escribe la marca con `Ledger::appendPunch()`, con la hora original.
4. Marca la bandeja como incorporada con `punch_uid` y `incorporated_at = now()`.

El libro no se relaja: la marca entra por el mismo camino, con el mismo trigger y la misma cola de
sellado. Lo único distinto es de dónde salió la hora y que queda anotado.

## Qué se puede y qué no se puede editar

- `alternative_event` es append-only: no se borra, no se editan los datos de captura y sólo se permite
  **una** transición de pendiente a incorporada.
- El evento duplicado se descarta por la PK `event_uid`, no por una comprobación optimista.
- Un evento con firma inválida se rechaza antes de tocar la base.
- El recibo de una marca alterna (`GET /recibos/<uid>`) incluye `record.alternative` con la fuente, el
  terminal, la referencia de reloj, el desvío y la hora de incorporación.

## Pruebas

```sh
composer test                                     # incluye AlternativaTest, AlternativaHttpTest, RegistroJornadaTest
node --test web/tests/alternativa.test.mjs        # cola del terminal sin red
```

La suite PHP crea bases desechables y comprueba, entre otras cosas, que 5 marcas offline entran con su
hora original, que `bin/verify-chain` sale en 0, que un segundo envío no crea filas, que un reloj
desviado 10 minutos queda declarado y que el documento de la Disposición Cuarta lo dice.

La suite del terminal (`node --test`) comprueba además el corte de energía: con el almacén que
sobrevive y un reloj monótono nuevo, `rehidratar()` recupera la referencia, se sigue fichando sin red,
`occurred_at` sale de la referencia + el tiempo de pared transcurrido y el desvío declarado es el
conocido en la sincronización; y que un terminal que nunca sincronizó sigue sin capturar.
