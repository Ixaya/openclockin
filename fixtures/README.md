# Vectores de prueba (RFC 3161)

Estos ficheros son bytes DER reales, **generados con OpenSSL 3** (`openssl ts`), no escritos a mano.
El objetivo es que los tests comparen nuestro codificador contra otra implementación de RFC 3161 y no
contra nosotros mismos.

Se regeneran con:

```
composer fixtures
```

`tools/make-fixtures.php` crea en un directorio temporal una CA y un certificado TSA con
`extendedKeyUsage=timeStamping` (RFC 3161 §2.3), produce cada vector y **falla** si OpenSSL no puede
volver a leerlo o si su propia verificación no pasa.

## Ficheros

| Fichero | Bytes | Qué es |
|---|---|---|
| `payload.bin` | 37 | El contenido que se sella en los vectores: `marca-de-entrada-2026-12-13T08:00:00Z` |
| `request-sha256.der` | 65 | `TimeStampReq` de `openssl ts -query`: SHA-256, política `1.2.3.4.1`, `certReq`, sin nonce |
| `response-granted.der` | 2666 | `TimeStampResp` concedida y firmada por la TSA de pruebas |
| `token-granted.der` | 2657 | El `TimeStampToken` CMS de la anterior, aislado con `-token_out` |
| `response-rejection-policy.der` | 50 | Rechazo por política no ofrecida: `failInfo` = `unacceptedPolicy` (bit 15) |
| `response-rejection-badalg.der` | 57 | Rechazo por algoritmo no soportado: `failInfo` = `badAlg` (bit 0) |
| `response-unknown-extension.der` | 2603 | Concedida cuyo `TSTInfo` lleva una extensión `1.2.3.4.99` que el parser no conoce |

Huellas SHA-256 (las imprime `composer fixtures`):

```
request-sha256.der                 b39676e6e6e15adfae73a1b3612f0d2ecef2bcbc67a7a6dc50104b910818d039
response-granted.der               e6149cbca2ab8a9097c70f9df37cbd02ce205c7f48f20a41f0b4bf26849acaeb
token-granted.der                  869515bd10a7c0642030e03175aa8deb869726a19225554d4d12730af617c406
response-rejection-policy.der      ea1506a06d0e856b9c1f9941ba184a3c978701ce638d2ee472a6c0e6d7ab3292
response-rejection-badalg.der      8fe683dc755fdab2a36a1945b92a1fd284efa1f8a32cb1e242d7db40d9158454
response-unknown-extension.der     f63e5c9dbcb90f907fea52f462be14ac57b55158d1dfba072c0ea141227aedbf
```

## Valores que afirman los tests

Del vector concedido (`response-granted.der`), que es el que el parser debe devolver campo por campo:

| Campo (NOM-151 A.4.2) | Valor |
|---|---|
| versión | `1` |
| política | `1.2.3.4.1` |
| algoritmo de la huella | `2.16.840.1.101.3.4.2.1` (SHA-256) |
| huella | `4973796036D164204D871C6219AE60790F923FB2739AB4CC859A36D7D604B697` |
| `serialNumber` | `429` (`0x01AD`) |
| `genTime` | `2026-12-13T07:48:01Z` |
| extensiones | ninguna |

El vector con extensión reutiliza ese mismo `TSTInfo` y le añade `1.2.3.4.99` con valor
`DEADBEEF00` (no crítica), así que sus cinco campos son idénticos.

## Por qué no se regeneran en cada `composer test`

`genTime` y las claves se generan al vuelo: regenerar cambia los bytes y obliga a actualizar los
valores esperados de los tests. Preferimos vectores fijos y auditables, generados una vez y versionados.
La regeneración es una decisión consciente, no parte del build.

## Cómo se comprobó que los vectores son buenos

- `request-sha256.der` lo emitieron `openssl ts -query` y `openssl asn1parse`; nuestro
  `TimeStampRequest` produce **el mismo octeto a octeto** (test `TimeStampRequestTest`).
- `response-granted.der` pasa `openssl ts -verify -data payload.bin -CAfile ca.crt -untrusted tsa.crt`
  → `Verification: OK`. Lo imprime `composer fixtures`.
- `response-unknown-extension.der`: OpenSSL no permite añadir extensiones a un `TSTInfo`, así que ese
  único vector se compone con nuestras clases y se re-firma con `openssl cms`; el script falla si
  `openssl ts -reply -text` no ve la extensión `1.2.3.4.99` dentro del fichero.
- Una solicitud **nuestra** con nonce (`0xC0FFEE`) la acepta OpenSSL: `openssl ts -reply` la concede y
  devuelve el nonce. `openssl ts -query` no sabe emitir nonces, así que ese camino no puede cubrirse con
  un vector de OpenSSL; se cubre preguntándole a OpenSSL si nuestra estructura le sirve.
