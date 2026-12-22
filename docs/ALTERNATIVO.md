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
| Cola del terminal | `web/app/utils/alternativa.ts` | Guarda la marca en el almacenamiento del aparato con la hora del último reloj de referencia sincronizado; la firma con HMAC-SHA256. |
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

1. El terminal sincroniza una vez con `GET /api/estado` y guarda `servidor.ahoraUtc`.
2. Al fichar sin red, `ColaAlternativa::capturar()` calcula el instante como
   **referencia + tiempo monótono transcurrido**, no con la hora de pared del aparato.
3. Si el reloj de pared está desviado, `clock_offset_seconds` lo declara (positivo = adelantado).
   La hora de la marca sigue siendo la de la referencia.
4. Si el terminal no tiene referencia (arrancó sin red), **no se captura**: `SinReferenciaDeTiempo`.
   No se inventa la hora.
5. El evento se firma y se guarda en el almacén local. Un envío fallido no borra nada.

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
