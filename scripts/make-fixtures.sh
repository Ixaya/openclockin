#!/usr/bin/env bash
# Regenera los fixtures de sello de tiempo (RFC 3161) con una TSA local de pruebas.
#
# Esto NO es un PSC: la autoridad la genera este script, con un certificado
# autofirmado, sólo para poder probar la estructura del token y la cadena de
# evidencia sin contratar a nadie. Los tokens de un PSC de verdad llegan en otra
# tarjeta (integración), no aquí.
#
# Uso: scripts/make-fixtures.sh
set -euo pipefail

ROOT=$(cd "$(dirname "$0")/.." && pwd)
OUT="$ROOT/fixtures/local-tsa"
PHP=${PHP:-php}
OPENSSL=${OPENSSL:-openssl}

mkdir -p "$OUT"
CANONICAL=$("$PHP" "$ROOT/scripts/fixture-digest.php" | head -1)
DIGEST=$(cat "$OUT/punch-digest.hex")
echo "documento canónico: $CANONICAL"
echo "huella de la marca:  $DIGEST"

# Certificado de la TSA de pruebas: autofirmado, con EKU timeStamping (RFC 3161 §2.3).
"$OPENSSL" req -x509 -newkey rsa:2048 -sha256 -days 3650 -nodes \
    -subj "/C=MX/O=Ixaya Test Fixture/CN=OpenClockIn Local Test TSA" \
    -addext "basicConstraints=critical,CA:false" \
    -addext "keyUsage=critical,digitalSignature" \
    -addext "extendedKeyUsage=critical,timeStamping" \
    -keyout "$OUT/tsa.key" -out "$OUT/tsa.crt" >/dev/null 2>&1

cat > "$OUT/tsa.cnf" <<EOF
[ tsa ]
default_tsa = tsa_config
[ tsa_config ]
dir = $OUT
serial = \$dir/serial
crypto_device = builtin
signer_cert = \$dir/tsa.crt
certs = \$dir/tsa.crt
signer_key = \$dir/tsa.key
signer_digest = sha256
default_policy = 1.2.3.4.1
other_policies = 1.2.3.4.1
digests = sha256
accuracy = secs:1
ordering = yes
tsa_name = yes
ess_cert_id_chain = no
ess_cert_id_alg = sha256
EOF

printf '02\n' > "$OUT/serial"
"$OPENSSL" ts -query -digest "$DIGEST" -sha256 -cert -out "$OUT/request.tsq"
"$OPENSSL" ts -reply -config "$OUT/tsa.cnf" -queryfile "$OUT/request.tsq" -token_out -out "$OUT/punch.token.der"

# Refrendo (A.4.2.f): se sella el SHA-256 del token anterior, no la marca.
TOKEN_SHA=$(sha256sum "$OUT/punch.token.der" | cut -d' ' -f1)
"$OPENSSL" ts -query -digest "$TOKEN_SHA" -sha256 -cert -out "$OUT/refresh.tsq"
"$OPENSSL" ts -reply -config "$OUT/tsa.cnf" -queryfile "$OUT/refresh.tsq" -token_out -out "$OUT/refresh.token.der"

GEN_TIME=$("$OPENSSL" ts -reply -token_in -in "$OUT/punch.token.der" -text | awk -F': ' '/^Time stamp:/ {print $2}')
REFRESH_GEN_TIME=$("$OPENSSL" ts -reply -token_in -in "$OUT/refresh.token.der" -text | awk -F': ' '/^Time stamp:/ {print $2}')
SERIAL=$("$OPENSSL" ts -reply -token_in -in "$OUT/punch.token.der" -text | awk -F'0x' '/^Serial number:/ {print $2}')
REFRESH_SERIAL=$("$OPENSSL" ts -reply -token_in -in "$OUT/refresh.token.der" -text | awk -F'0x' '/^Serial number:/ {print $2}')

"$PHP" -r '
$out = $argv[1];
$iso = static fn (string $value): string => (new DateTimeImmutable($value))->setTimezone(new DateTimeZone("UTC"))->format("Y-m-d\\TH:i:s.u\\Z");
$data = [
    "note" => "TSA local de pruebas, generada por scripts/make-fixtures.sh. No es un PSC.",
    "punch" => [
        "uid" => "3f1c9f3a-6c2b-4c2e-9e0d-2b7a5c1d8e4f",
        "worker_code" => "EMP-001",
        "site_code" => "MTY-01",
        "shift_date" => "2026-12-13",
        "kind" => "in",
        "occurred_at" => "2026-12-13T14:03:07.123456Z",
        "origin" => "web",
    ],
    "record_hash" => $argv[2],
    "seal" => [
        "token" => "punch.token.der",
        "message_imprint" => $argv[2],
        "policy_oid" => "1.2.3.4.1",
        "serial_number" => ltrim($argv[3], "0") ?: "0",
        "gen_time" => $iso($argv[4]),
        "tsa_cert" => "tsa.crt",
    ],
    "refresh" => [
        "token" => "refresh.token.der",
        "message_imprint" => $argv[5],
        "policy_oid" => "1.2.3.4.1",
        "serial_number" => ltrim($argv[6], "0") ?: "0",
        "gen_time" => $iso($argv[7]),
    ],
];
file_put_contents($out, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
' "$OUT/expected.json" "$DIGEST" "$SERIAL" "$GEN_TIME" "$TOKEN_SHA" "$REFRESH_SERIAL" "$REFRESH_GEN_TIME"

rm -f "$OUT/tsa.key" "$OUT/serial" "$OUT/request.tsq" "$OUT/refresh.tsq" "$OUT/punch-digest.hex"
echo "fixtures escritos en $OUT"
ls -l "$OUT"
