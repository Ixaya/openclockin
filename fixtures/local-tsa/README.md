# Fixtures de sello de tiempo (TSA local)

**Esto no es un PSC.** Los tokens de este directorio los emite una autoridad de sellado
generada por `scripts/make-fixtures.sh`, con un certificado autofirmado, sólo para poder
probar la estructura del `TimeStampToken`, la huella que compromete y la verificación de la
cadena sin contratar a un prestador acreditado.

La prueba contra un PSC de verdad —y el certificado real para `OPENCLOCKIN_TSA_CAFILE`— son
otra pieza del producto, y dependen de que la empresa contrate uno. Mientras eso no exista,
el producto **no** promete cumplimiento de NOM-151: entrega el mecanismo.

## Qué hay

| Fichero | Qué es |
|---|---|
| `expected.json` | La marca de fixture (valores exactos), su `record_hash`, y los campos del sello y del refrendo. |
| `punch.token.der` | `TimeStampToken` (CMS) sobre el hash de la marca de fixture. |
| `refresh.token.der` | `TimeStampToken` sobre el SHA-256 de `punch.token.der` (refrendo, A.4.2.f). |
| `tsa.crt` | Certificado autofirmado de la TSA de pruebas (el que se pasa como CA al verificar). |
| `tsa.cnf` | Configuración de la TSA con la que se emitieron los tokens. |

El servidor usa `punch.token.der` para verificar **su** huella; si se regenera el fixture,
el `record_hash` de `expected.json` cambia y los tests lo detectan.

## Regenerarlos

```sh
scripts/make-fixtures.sh      # requiere openssl 3 y php
```

Los tokens cambian en cada ejecución (serial y `genTime` son nuevos), así que regenerar
implica volver a revisar `expected.json` en el diff. Es a propósito: nada de esto se firma
con una llave que se guarde en el repositorio.
