#!/usr/bin/env bash
# Genera o regenera una TSA local de pruebas (RFC 3161) en un directorio.
#
# Esto NO es un PSC: el certificado es autofirmado y su clave vive en el directorio que se
# le diga. Sirve para probar el transporte, la cola de sellado y el guardado del token sin
# contratar a nadie, y para que `bin/seal-worker` se pueda correr a mano en desarrollo.
#
# Uso: scripts/make-local-tsa.sh [directorio]     (por omisión: var/local-tsa)
#
# `LOCAL_TSA_POLICY` fija la política (OID) que la TSA anuncia y acepta; por omisión
# `1.2.3.4.1`. Sirve para tener dos TSAs de pruebas con políticas distintas y comprobar que
# el producto sella con una o con otra según lo que diga el registro de proveedores.
#
# El directorio no se versiona. En producción esto no se usa: con APP_ENV=production el
# producto se niega a sellar con el transporte de fixtures.
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
DIR=${1:-$ROOT/var/local-tsa}
OPENSSL=${OPENSSL:-openssl}
POLICY=${LOCAL_TSA_POLICY:-1.2.3.4.1}

case "$POLICY" in
    *[!0-9.]*|.*|*.|*..*|"")
        echo "LOCAL_TSA_POLICY no es un OID: $POLICY" >&2
        exit 2
        ;;
esac

mkdir -p "$DIR"
DIR=$(cd "$DIR" && pwd)

if [ -f "$DIR/tsa.key" ] && [ -f "$DIR/tsa.crt" ] && [ -f "$DIR/tsa.cnf" ]; then
    echo "ya existe una TSA local en $DIR (no se toca; bórrela para regenerarla)"
    exit 0
fi

"$OPENSSL" req -x509 -newkey rsa:2048 -sha256 -days 365 -nodes \
    -subj "/C=MX/O=Ixaya Local Test TSA/CN=OpenClockIn Local Test TSA" \
    -addext "basicConstraints=critical,CA:false" \
    -addext "keyUsage=critical,digitalSignature" \
    -addext "extendedKeyUsage=critical,timeStamping" \
    -keyout "$DIR/tsa.key" -out "$DIR/tsa.crt" >/dev/null 2>&1

cat > "$DIR/tsa.cnf" <<EOF
[ tsa ]
default_tsa = tsa_config
[ tsa_config ]
dir = $DIR
serial = \$dir/serial
crypto_device = builtin
signer_cert = \$dir/tsa.crt
certs = \$dir/tsa.crt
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

# La serie la incrementa openssl; sin fichero no firma.
[ -f "$DIR/serial" ] || printf '01\n' > "$DIR/serial"

chmod 600 "$DIR/tsa.key"
echo "TSA local de pruebas lista en $DIR"
echo "  certificado (CA para verificar): $DIR/tsa.crt"
echo "  usar con: OPENCLOCKIN_PSC_TRANSPORT=fixture OPENCLOCKIN_PSC_FIXTURE_DIR=$DIR"
echo "  verificar tokens: OPENCLOCKIN_TSA_CAFILE=$DIR/tsa.crt"
