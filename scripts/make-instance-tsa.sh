#!/usr/bin/env bash
# Genera la TSA **propia de la instancia**: una CA local y un certificado de sellado
# emitido por ella, con la política de sellado que se le diga.
#
# Esto **no es un PSC** y no produce constancias NOM-151: emite sellos de tiempo RFC 3161
# firmados con una clave que vive en esta instalación. Sirve para tres cosas y sólo ésas:
# probar el camino completo de sellado sin contratar a nadie, enseñar el producto con un
# token de verdad (etiquetado «sello propio») y que un cliente selle con su propia clave
# sin depender de un tercero. Emitir sellos a terceros es otra actividad y exige
# acreditación (ver `docs/INSTANCE-TSA.md`).
#
# Uso: scripts/make-instance-tsa.sh [directorio]     (por omisión: var/instance-tsa)
#
#   INSTANCE_TSA_POLICY   OID de la política que la TSA anuncia y acepta.
#                         Por omisión 1.3.6.1.4.1.32473.1.1 (arco de ejemplo, RFC 5612);
#                         una instalación de verdad pone el suyo.
#   INSTANCE_TSA_ORG      O de los dos certificados (por omisión «OpenClockIn instance»).
#   INSTANCE_TSA_DAYS     Días de validez del certificado de la TSA (por omisión 825).
#   CA_DAYS               Días de validez de la CA (por omisión 3650).
#
# Deja en el directorio: `ca.crt` y `ca.key` (la CA), `tsa.crt` y `tsa.key` (el firmante),
# `tsa-chain.pem` (firmante + CA, lo que viaja en el token) y `tsa.cnf` + `serial` (la
# configuración y la serie monótona que incrementa `openssl ts -reply`).
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
DIR=${1:-$ROOT/var/instance-tsa}
OPENSSL=${OPENSSL:-openssl}
POLICY=${INSTANCE_TSA_POLICY:-1.3.6.1.4.1.32473.1.1}
ORG=${INSTANCE_TSA_ORG:-OpenClockIn instance}
TSA_DAYS=${INSTANCE_TSA_DAYS:-825}
CA_DAYS=${CA_DAYS:-3650}

case "$POLICY" in
    *[!0-9.]*|.*|*.|*..*|"")
        echo "INSTANCE_TSA_POLICY no es un OID: $POLICY" >&2
        exit 2
        ;;
esac

case "$TSA_DAYS" in *[!0-9]*|"") echo "INSTANCE_TSA_DAYS no es un número: $TSA_DAYS" >&2; exit 2 ;; esac
case "$CA_DAYS" in *[!0-9]*|"") echo "CA_DAYS no es un número: $CA_DAYS" >&2; exit 2 ;; esac

mkdir -p "$DIR"
DIR=$(cd "$DIR" && pwd)

if [ -f "$DIR/tsa.key" ] || [ -f "$DIR/tsa.crt" ] || [ -f "$DIR/tsa.cnf" ]; then
    echo "ya existe una TSA de instancia en $DIR (no se toca; muévala para regenerarla)" >&2
    exit 3
fi

umask 077

# 1. La CA de la instancia: es la que se le pasa a `openssl ts -verify -CAfile` y a
#    OPENCLOCKIN_TSA_CAFILE. Clave sólo de firma de certificados, con pathlen:0.
"$OPENSSL" req -x509 -newkey rsa:2048 -sha256 -days "$CA_DAYS" -nodes \
    -subj "/C=MX/O=$ORG/CN=$ORG CA" \
    -addext "basicConstraints=critical,CA:true,pathlen:0" \
    -addext "keyUsage=critical,keyCertSign,cRLSign" \
    -addext "subjectKeyIdentifier=hash" \
    -keyout "$DIR/ca.key" -out "$DIR/ca.crt" >/dev/null 2>&1

# 2. El firmante de sellos. `extendedKeyUsage = critical, timeStamping` no es opcional:
#    sin esa extensión (y crítica) `openssl ts -verify` rechaza el token.
"$OPENSSL" req -new -newkey rsa:2048 -sha256 -nodes \
    -subj "/C=MX/O=$ORG/CN=$ORG TSA" \
    -keyout "$DIR/tsa.key" -out "$DIR/tsa.csr" >/dev/null 2>&1

cat > "$DIR/tsa.ext" <<'EOF'
basicConstraints = critical, CA:FALSE
keyUsage = critical, digitalSignature
extendedKeyUsage = critical, timeStamping
subjectKeyIdentifier = hash
authorityKeyIdentifier = keyid, issuer
EOF

"$OPENSSL" x509 -req -in "$DIR/tsa.csr" -CA "$DIR/ca.crt" -CAkey "$DIR/ca.key" \
    -CAcreateserial -days "$TSA_DAYS" -sha256 -extfile "$DIR/tsa.ext" \
    -out "$DIR/tsa.crt" >/dev/null 2>&1

# El token lleva firmante **y** CA: quien lo recibe puede verificar con `ca.crt` sin
# tener que adivinar de dónde salió el certificado del firmante. En `certs` va sólo la CA
# porque el firmante (`signer_cert`) openssl lo mete siempre: ponerlo otra vez lo duplica.
cat "$DIR/tsa.crt" "$DIR/ca.crt" > "$DIR/tsa-chain.pem"

# 3. Configuración de `openssl ts -reply`. `ess_cert_id_chain = no` es deliberado: con
#    `yes`, OpenSSL 3.5 rechaza la verificación del token con «ess cert id wrong order»
#    (medido). La cadena ya viaja en `certs`, que es lo que hace falta.
cat > "$DIR/tsa.cnf" <<EOF
[ tsa ]
default_tsa = tsa_config
[ tsa_config ]
dir = $DIR
serial = \$dir/serial
crypto_device = builtin
signer_cert = \$dir/tsa.crt
certs = \$dir/ca.crt
signer_key = \$dir/tsa.key
signer_digest = sha256
default_policy = $POLICY
other_policies = $POLICY
digests = sha256
accuracy = secs:1
ordering = yes
tsa_name = yes
ess_cert_id_chain = no
ess_cert_id_alg = sha256
EOF

# 4. La serie. La incrementa `openssl ts -reply` bajo el candado de `bin/tsa-serve`; el
#    fichero sobrevive a los reinicios, así que un serialNumber nunca se repite.
[ -f "$DIR/serial" ] || printf '01\n' > "$DIR/serial"

rm -f "$DIR/tsa.csr" "$DIR/tsa.ext" "$DIR/ca.srl"
chmod 600 "$DIR/ca.key" "$DIR/tsa.key"
chmod 644 "$DIR/ca.crt" "$DIR/tsa.crt" "$DIR/tsa-chain.pem" "$DIR/tsa.cnf" "$DIR/serial"

echo "TSA propia de la instancia lista en $DIR"
echo "  firmante:   $DIR/tsa.crt (extendedKeyUsage = critical, timeStamping)"
echo "  CA para verificar: $DIR/ca.crt"
echo "  política:   $POLICY"
echo
echo "  arrancar:   OPENCLOCKIN_TSA_DIR=$DIR bin/tsa-serve"
echo "  verificar:  openssl ts -verify -token_in -in token.der -data <huella> -CAfile $DIR/ca.crt"
echo "  en el producto: OPENCLOCKIN_TSA_CAFILE=$DIR/ca.crt"
echo
echo "Esto es un sello propio: acredita integridad y hora de esta instalación,"
echo "no es una constancia de conservación NOM-151 (eso lo emite un PSC acreditado)."
