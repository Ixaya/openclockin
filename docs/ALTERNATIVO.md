# Registro alternativo (STPS, Disposición Séptima fracción VI)

Cuando el kiosko no tiene red —o no tiene luz, o la persona no puede llegar al terminal— la
marca **se toma igual** y **entra al libro cuando vuelven las condiciones**, conservando la
fecha y la hora originales. Esto es lo que hay montado para eso, y por qué está montado así.

Norma de referencia: **DOF 16/12/2026**, Disposición Séptima, fracción VI. Mapa completo de la
norma en `stps-registro-jornada.md` (documento de cumplimiento, no de este repositorio).

## En una frase

La marca alternativa **no es una marca especial**: es una marca normal que declara una hora que
no puso el servidor. Lo único nuevo es `origin = 'alternativo'` (un valor más de un campo que el
documento canónico ya tenía) y la anotación `punch_alternativo`, que dice de dónde vino, con qué
reloj se tomó y cuándo se incorporó.

## Las cuatro piezas

| Pieza | Dónde | Qué hace |
| --- | --- | --- |
| Kiosko sin red | `src/Terminal/` | Apunta en el disco del terminal, con la hora del último reloj de referencia sincronizado, y entrega al volver la red. |
| Incorporación | `src/Alternativo/IngestaAlternativa.php` | Mete la marca por el camino normal del libro (`Ledger::appendPunch`), una sola vez por identificador de evento. |
| Fichero de contingencia | `src/Alternativo/FicheroContingencia.php`, `bin/alternativo-import` | CSV o JSON **firmado** con la misma idempotencia, para centros sin terminal propio. |
| Lectura | `src/Http/Views.php`, `src/Informe.php` | El panel distingue la marca alternativa y el registro exportado la declara, con su desfase. |

## 1. Kiosko sin red

`bin/terminal` es el terminal. Órdenes:

```bash
# 1) sincronizar el reloj del kiosko contra el servidor (una vez al día, o al arrancar)
php bin/terminal reloj --dir=/var/lib/openclockin/terminal --servidor=https://fichaje.ejemplo.mx

# 2) fichar (con red o sin ella: siempre apunta primero, luego intenta entregar)
php bin/terminal fichar --dir=… --centro=MTY-01 --device=KIOSKO-1 --persona=EMP-001 --tipo=entrada

# 3) qué queda pendiente y entrega cuando vuelve la red
php bin/terminal pendientes --dir=… --json
php bin/terminal sincronizar --dir=… --servidor=… --token=…
```

Orden de las operaciones, que es la garantía frente a un corte de energía:

1. se toma la hora (**la del último reloj de referencia**, no la del aparato);
2. la marca **se escribe en el disco del terminal** —antes de intentar nada por la red—;
3. se intenta entregar; si no hay red, la marca ya está a salvo y su estado es `alternativo`;
4. al volver la red, `sincronizar` entrega lo pendiente y vacía la cola del terminal.

### El reloj: se corrige, no se inventa

`RelojTerminal` guarda `referencia` (el instante del servidor) y `desfase_segundos` (cuánto iba
desviado el reloj del aparato en esa sincronización). La hora de una marca es:

```
ahora = referencia + (reloj_del_aparato_ahora − reloj_del_aparato_al_sincronizar)
```

Es una corrección **por diferencia**: si el aparato va 10 minutos adelantado, la marca sale con
la hora buena y el desvío queda anotado (`offset_seconds = 600`), que es lo que el registro
exportado declara. Si el terminal **nunca** se sincronizó, no se finge un desvío de cero: la
marca se toma con la hora del aparato, `offset_seconds` queda `NULL` y la pantalla dice
«desvío del reloj: desconocido».

En la base, `punch_alternativo` exige que `clock_reference_at` y `offset_seconds` vayan juntos o
no vayan: media verdad no se guarda.

## 2. Incorporación: idempotencia por identificador de evento

- La identidad es `event_id` (el identificador del evento en el terminal, o el de la fila del
  fichero). En la base es `punch_alternativo.event_id UNIQUE`: **la garantía la pone el índice**,
  no una consulta previa.
- Un `pg_advisory_xact_lock` por `event_id` serializa dos incorporaciones simultáneas del mismo
  evento.
- Si el evento ya estaba, se devuelve la marca que había con `duplicado = true`: **no se crea
  nada y no se toca nada**. El duplicado se descarta, no se «arregla».
- La marca entra con `occurred_at` = la hora declarada, `shift_date` calculada con la zona
  horaria del centro (`AT TIME ZONE`) y `origin = 'alternativo'`.
- La hora de incorporación queda en `punch_alternativo.incorporated_at`, para que el desfase de
  incorporación sea visible y declarable.

Lo que no se hace, a propósito:

- no se recalcula la hora con el reloj del servidor (sería inventarla);
- no se relaja el libro: mismos triggers, mismo hash, misma cola de sellado;
- no se añade ningún campo al documento canónico v1 (si se añadiera uno, cambiarían todos los
  hashes ya emitidos). `origin` ya estaba; lo que se añade es un valor.

Un evento imposible (persona de baja, centro inexistente, hora más de un día en el futuro) se
**rechaza con motivo** y no tumba la entrega de los demás.

## 3. Fichero de contingencia

Para un centro sin terminal: alguien llena la hoja, la convierte en fichero y la firma con el
secreto compartido. Se importa con:

```bash
php bin/alternativo-import --fichero=contingencia.csv --secreto="$OPENCLOCKIN_CONTINGENCIA_SECRETO"
```

El secreto también se puede dar en `OPENCLOCKIN_CONTINGENCIA_SECRETO`. **Sin secreto no se
rechaza el fichero, pero el acta dice «firma no verificada»**: no se finge que estaba firmado.
Con secreto configurado, un fichero sin firma o con firma que no cuadra no entra.

### Formato CSV

```
# openclockin/contingencia/v1
# firma: hmac-sha256=<hex>
evento;persona;centro;tipo;hora;desfase_segundos;reloj_referencia
cont-1;EMP-001;MTY-01;in;2026-12-14T15:00:00.000000Z;600;2026-12-14T14:00:00.000000Z
```

La firma cubre los **bytes exactos** del bloque de datos (la línea de cabecera y todas las
filas), sin reordenar nada. `hora` acepta el formato canónico (`…T…Z` con microsegundos) y
también `YYYY-MM-DD HH:MM` —todo se interpreta como UTC: adivinar una zona sería inventarla—.

### Formato JSON

```json
{
  "canon": "openclockin/contingencia/v1",
  "marcas": [
    {
      "evento": "cont-1",
      "persona": "EMP-001",
      "centro": "MTY-01",
      "tipo": "in",
      "hora": "2026-12-14T15:00:00.000000Z",
      "desfase_segundos": 600,
      "reloj_referencia": "2026-12-14T14:00:00.000000Z"
    }
  ],
  "firma": { "alg": "hmac-sha256", "valor": "<hex>" }
}
```

La firma cubre el `CanonicalJson` del documento **sin** el campo `firma`.
`FicheroContingencia::firmarJson()` emite exactamente esto, para que el emisor y el receptor no
usen dos recetas parecidas.

Importar dos veces el mismo fichero da la segunda vez `incorporadas: 0` y
`duplicadas (descartadas): N`.

## 4. Entrega por HTTP (el kiosko al servidor)

`POST /api/alternativo`, autenticado con `Authorization: Bearer <OPENCLOCKIN_TERMINAL_TOKEN>`
(un kiosko no es una persona: no tiene contraseña que caduque). Sin la variable configurada la
ruta contesta **503 con el motivo**, no queda abierta «por si acaso».

```json
{ "eventos": [ { "evento": "…", "persona": "EMP-001", "centro": "MTY-01", "tipo": "in",
                 "hora": "2026-12-22T19:34:01.000000Z", "canal": "kiosco",
                 "dispositivo": "KIOSKO-1", "reloj_referencia": "…", "desfase_segundos": 0 } ] }
```

Respuesta (el acta, marca por marca, para que el terminal vacíe su cola sin adivinar):

```json
{ "aceptadas": 5, "duplicadas": 0,
  "marcas": [ { "evento": "…", "uid": "…", "occurred_at": "…", "duplicado": false, … } ],
  "rechazadas": [] }
```

`duplicado = true` también significa «el libro ya la tiene», así que también se saca de la cola.

## 5. Cómo se ve

- **Panel y pantalla de marcas**: una marca alternativa no se pinta como una marca en línea.
  Lleva `alternativa` en negrita, el canal, la frase «hora original conservada», el desvío
  conocido (o «desconocido») y la hora de incorporación.
- **Registro exportado (informe del periodo, CSV)**: dos columnas nuevas,
  `marcas_alternativas` y `desfase_alternativo_minutos`, por fila de día y en el total de cada
  persona. El detalle por marca (`alternativas_detalle`) está en el informe que se usa para
  generar el documento.

### Contrato para el registro de la Disposición Cuarta

El generador del registro exportable (JSON/CSV/PDF, Disposición Cuarta) debe declarar, por cada
marca incluida:

| Campo | Origen | Nota |
| --- | --- | --- |
| `origen` | `punch.origin` | `alternativo` cuando se tomó sin red o por fichero. |
| `hora_declarada` | `punch_alternativo.captured_at` | La hora original; es la misma que `punch.occurred_at`. |
| `reloj_referencia` | `punch_alternativo.clock_reference_at` | `null` = el terminal no tenía referencia. |
| `desfase_segundos` | `punch_alternativo.offset_seconds` | Positivo = el terminal iba adelantado. |
| `incorporada_en` | `punch_alternativo.incorporated_at` | Cuándo entró al libro. |
| `canal` | `punch_alternativo.canal` | `kiosco` o `fichero`. |

`PunchReader::recent()` ya devuelve `alternativa`, `desfase_segundos`, `alt_canal`,
`alt_device` y `alt_incorporado_en` para cada marca, y `Informe::build()` cuenta y detalla las
alternativas por día. Quien genere el documento no necesita consultar la tabla por su cuenta.

## 6. Lo que este mecanismo no hace

- **No arregla el reloj del terminal**: lo mide y lo declara. Un aparato con el reloj mal
  configurado sigue necesitando que alguien lo arregle.
- **No acepta marcas sin identificador**: sin `event_id` no hay idempotencia, y sin idempotencia
  el reintento duplicaría. El fichero de contingencia lo exige en su primera columna.
- **No certifica la firma del fichero sin secreto**: si la instancia no tiene secreto, el acta lo
  dice.
- **No declara conformidad con la STPS**: entrega el mecanismo; la conformidad la declara el
  patrón.
