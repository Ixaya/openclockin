# La TSA propia de la instancia

`bin/tsa-serve` es un proveedor **RFC 3161** completo que firma con la clave de esta
instalación: responde `POST /` con `application/timestamp-query` y devuelve
`application/timestamp-reply` con un token firmado, con su `serialNumber`, su política, el
**nonce** que se le mandó y el certificado cuando se le pide (`certReq`).

## Qué es y qué no es

Es un sello de tiempo criptográficamente válido: `openssl ts -verify -CAfile <ca>` lo
acepta, y acredita que el documento existía con ese contenido en el instante `genTime`.

**No es un PSC** y sus sellos **no son constancias de conservación NOM-151**. Lo que separa
una cosa de la otra no es el protocolo —es el mismo RFC 3161—, es **quién firma**: una
constancia de conservación sólo la puede emitir un prestador de servicios de certificación
acreditado por la Secretaría de Economía. Por eso el producto guarda el nivel `self_signed`
y lo llama **«sello propio»**, nunca «proveedor certificado» ni «cumple NOM-151».

Lo que sí resuelve, y es lo que se pidió:

1. **Probar el camino completo sin contratar a nadie**: petición HTTP, CMS firmado, token
   guardado, `openssl ts -verify`. La suite tenía fixtures estáticos; ahora tiene una TSA.
2. **Enseñar el producto con un token de verdad**, etiquetado como sello de la instancia.
3. **Que un cliente selle con su propia clave** en su instancia, sin depender de un tercero.

## Límite que no se negocia

**No se ofrece como servicio público de sellado a terceros.** Emitir sellos de tiempo a
terceros es la actividad que regula el Código de Comercio y que exige acreditación como
PSC. Si algún día se quiere ofrecer «TSA gratuita para el mundo», antes va una opinión del
abogado por `compliance`. Aquí es para nuestras instancias y nuestras pruebas.

## Generar la clave, la CA y la serie

```sh
scripts/make-instance-tsa.sh var/instance-tsa
```

Deja en el directorio:

| Fichero | Qué es |
|---|---|
| `ca.crt` / `ca.key` | La CA de la instancia: es la que se le pasa a `-CAfile` y a `OPENCLOCKIN_TSA_CAFILE` |
| `tsa.crt` / `tsa.key` | El firmante, emitido por la CA, con `extendedKeyUsage = critical, timeStamping` |
| `tsa-chain.pem` | Firmante + CA (es lo que viaja dentro del token) |
| `tsa.cnf` | Configuración de `openssl ts -reply`: política, serie, cadena |
| `serial` | La serie monótona. La incrementa `openssl` bajo candado; sobrevive a los reinicios |

La política (`default_policy` en `tsa.cnf`) es propia y se declara al generarla:

```sh
INSTANCE_TSA_POLICY=1.3.6.1.4.1.<su-arco>.1.1 scripts/make-instance-tsa.sh var/instance-tsa
```

Por omisión usa `1.3.6.1.4.1.32473.1.1`, el arco reservado para ejemplos (RFC 5612). Una
instalación de verdad pone el suyo. `var/` no se versiona: no se commitea ninguna clave.

Sin `extendedKeyUsage = critical, timeStamping` en el certificado del firmante,
`openssl ts -verify` rechaza el token; el script lo pone y `bin/tsa-serve` no arranca sin
`ca.crt` y `tsa-chain.pem`, para no emitir sellos que nadie pueda comprobar.

## Arrancar

```sh
OPENCLOCKIN_TSA_DIR=$PWD/var/instance-tsa bin/tsa-serve
# o, para comprobar la configuración sin escuchar:
OPENCLOCKIN_TSA_DIR=$PWD/var/instance-tsa bin/tsa-serve --check
```

| Variable | Por omisión | Qué hace |
|---|---|---|
| `OPENCLOCKIN_TSA_DIR` | `var/instance-tsa` | Directorio con la clave, los certificados, `tsa.cnf` y `serial` |
| `OPENCLOCKIN_TSA_BIND` | `127.0.0.1` | IP **literal** en la que escuchar (un nombre se rechaza) |
| `OPENCLOCKIN_TSA_PORT` | `8318` | Puerto TCP |
| `OPENCLOCKIN_TSA_SECRET` | — | Credencial de instancia (**obligatoria** fuera de loopback, ≥ 32 caracteres) |
| `OPENCLOCKIN_TSA_NTP_SERVERS` | `pool.ntp.org` | Servidores de hora, separados por comas (`host` o `host:puerto`) |
| `OPENCLOCKIN_TSA_MAX_SKEW_SECONDS` | `5` | Desfase admitido respecto de NTP |
| `OPENCLOCKIN_TSA_ALLOW_UNSYNCED` | — | Arranca **sin** referencia de hora. Sólo pruebas; nunca con `APP_ENV=production` |
| `OPENCLOCKIN_OPENSSL` | `openssl` | Binario de openssl |

Códigos de salida: `0` bien · `1` no se pudo escuchar · `2` configuración inválida ·
`3` reloj no fiable · `4` exposición insegura · `5` activos de la TSA incompletos.

### Las tres compuertas de arranque

1. **Activos**: si falta cualquier fichero de la tabla, no arranca y los lista todos.
2. **Exposición**: por omisión escucha en `127.0.0.1`. Fuera de loopback **exige**
   `OPENCLOCKIN_TSA_SECRET`, y entonces cada `POST /` necesita
   `Authorization: Bearer <credencial>`. Sin credencial, no arranca: fallar al arrancar es
   mejor que escuchar sin puerta. La credencial no se pasa por argumento a propósito —la
   línea de órdenes la lee cualquiera con `ps`— y no se registra nunca en el log.
3. **Reloj**: pregunta la hora a un servidor NTP (SNTP, UDP 123) y **se niega a arrancar**
   si el desfase supera el umbral, o si no consigue referencia ninguna. Una TSA con el reloj
   mal firma el pasado, y el token declara `accuracy = secs:1`: por encima del umbral estaría
   afirmando una precisión que no tiene.

## Comprobar un sello a mano

```sh
printf 'documento de prueba\n' > /tmp/doc.bin
openssl ts -query -data /tmp/doc.bin -sha256 -cert -out /tmp/req.tsq
curl -sS -H 'Content-Type: application/timestamp-query' \
     --data-binary @/tmp/req.tsq http://127.0.0.1:8318/ -o /tmp/resp.tsr
openssl ts -reply -in /tmp/resp.tsr -text          # Status: Granted, Serial number, Nonce
openssl ts -reply -in /tmp/resp.tsr -token_out -out /tmp/token.der
openssl ts -verify -token_in -in /tmp/token.der -data /tmp/doc.bin -CAfile var/instance-tsa/ca.crt
```

`openssl ts -query` mete un nonce y la respuesta lo devuelve tal cual: sirve para saber que
el token contesta a *esta* petición y no a una repetida. El `serialNumber` sale del fichero
`serial` y sólo crece; dos sellos seguidos nunca comparten número y, tras reiniciar el
servicio, sigue donde estaba.

`GET /salud` (público, sin credencial) contesta el estado para un healthcheck: servicio,
nivel que declara, política, serie y el desfase medido. No lleva datos de nadie —a la TSA
sólo llega la huella SHA-256 del documento— y no es un endpoint para tomar decisiones de
negocio.

## Cómo lo usa el producto

El sellado del producto habla RFC 3161 con la URL que se le diga. Para sellar contra la TSA
propia:

```sh
export OPENCLOCKIN_PSC_TRANSPORT=http
export OPENCLOCKIN_PSC_URL=http://127.0.0.1:8318/
export OPENCLOCKIN_PSC_POLICY_OID=1.3.6.1.4.1.32473.1.1     # la misma de tsa.cnf
export OPENCLOCKIN_TSA_CAFILE=$PWD/var/instance-tsa/ca.crt   # para verificar el token
export OPENCLOCKIN_TSA_INSTANCE=1                            # declara el nivel
php bin/seal-worker
```

`OPENCLOCKIN_TSA_INSTANCE=1` es lo que hace que el sello se guarde con nivel `self_signed`
y no con el de un PSC acreditado. **Sólo sirve para bajar el nivel**: no hay ninguna forma
de usarlo para presentar un sello propio como constancia NOM-151. Si se apunta a
`bin/tsa-serve` sin declararlo, el producto guardaría el nivel por omisión de un PSC, que
sería mentira; por eso está aquí y no se deduce del endpoint.

Con el nivel guardado:

```sh
OPENCLOCKIN_TSA_CAFILE=$PWD/var/instance-tsa/ca.crt php bin/verify-chain
#   sello (nivel)          —   sello propio (self_signed)
#   sello (nota)           —   sello propio de la instancia: no es una constancia NOM-151

php bin/verify-receipt recibo.json --cafile var/instance-tsa/ca.crt
```

El recibo lleva `seal.level` = `self_signed`, la frase del nivel (la de `compliance`, igual
que los otros tres niveles) y `seal.level_note` con la negación. La pantalla de marcas
también lo dice: un sello propio no se anuncia como «sello» a secas.

En producción, el producto admite `http://` para esta TSA **sólo** si escucha en loopback
(127.0.0.1 / ::1): el tráfico no sale de la máquina. Para cualquier otro destino, HTTPS.

## Lo que esta pieza no hace (a propósito)

- **No hay TLS propio**: la TSA escucha en loopback, o va detrás de un proxy que termina TLS
  y autentica. No se inventa un servidor HTTPS con certificados que nadie valida.
- **No está registrada en `sealing_provider`** (la tabla de los doce PSC): esa tabla deriva
  el nivel de `kind` y del entorno, y `self_signed` es un nivel que hoy sólo puede declarar
  el entorno. Registrarla con su nivel pide decidir antes qué significa un proveedor
  `self_signed` en la base (y toca esquema); queda fuera de esta pieza.
- **Una petición a la vez**: la serie se firma bajo candado, así que dos peticiones
  simultáneas se pondrían en fila de todos modos. Un TSA interno que sella las marcas de una
  instalación no necesita más.
- **No se guarda ninguna petición ni ningún token** en el log. Lo que se sella es la huella
  de una marca y el log no es el sitio de la evidencia de nadie.
