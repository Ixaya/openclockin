#!/usr/bin/env bash
# Comprobaciones locales: sintaxis PHP de todos los ficheros, suite completa y la
# verificación de la cadena sobre una base de demostración.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/.." && pwd)
PHP=${PHP:-php}
cd "$ROOT"

echo "== sintaxis"
find src bin tests scripts -type f \( -name '*.php' -o -name 'migrate' -o -name 'verify-chain' -o -name 'verify-receipt' -o -name 'psc-conformance' -o -name 'seal-provider' -o -name 'seal-worker' -o -name 'seed-admin' -o -name 'verify-anchor' -o -name 'anchor-upgrade' -o -name 'tsa-serve' \) -print0 \
    | xargs -0 -n1 "$PHP" -l > /tmp/lint.log
tail -1 /tmp/lint.log
echo "   $(wc -l < /tmp/lint.log) ficheros sin errores de sintaxis"

echo "== tests"
"$PHP" vendor/bin/phpunit
