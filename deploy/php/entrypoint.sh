#!/bin/sh
# Arranque del contenedor `php`.
#
# 1. `bootstrap.php` espera a la base, aplica las migraciones que falten y dice en voz alta
#    si hay PSC configurado o no. Es idempotente: reiniciar el contenedor no reaplica lo ya
#    aplicado (`schema_migration` es la que decide, y cada migración va en su transacción).
# 2. Levanta php-fpm en primer plano, que es el proceso que supervisa Docker.
#
# No se reinicia la base ni se borra nada: el volumen es de quien instala.
set -eu

php /app/deploy/php/bootstrap.php

exec "$@"
