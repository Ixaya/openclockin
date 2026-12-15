# syntax=docker/dockerfile:1
#
# `php`: el API y las pantallas que sirve PHP, sobre php-fpm.
#
# Dos etapas. La primera resuelve `vendor/` con Composer (y ahí se queda todo lo de
# build, `require-dev` incluido: phpunit no viaja). La imagen que corre lleva el código,
# el autoloader de producción, las extensiones que `composer.json` exige y el binario
# `openssl`.
#
# Por qué `openssl` está: `src/OpensslTimestamp.php` verifica el token sellado con
# `openssl ts -verify`, no con código propio. Sin el binario, la verificación no puede
# decir «bueno» y el sello se informa como «sin verificar» — que es honesto, pero deja al
# producto sin su comprobación externa.
#
# Comprobación de que la imagen no lleva lo de build:
#   docker run --rm --entrypoint ls openclockin-php:local /app       # sin tests/ ni node_modules
#   docker run --rm --entrypoint sh openclockin-php:local -c 'php -m | grep pdo_pgsql; openssl version'
#
# Las versiones están fijadas a propósito: una instalación de terceros no debe recibir
# «la última de PHP» sin avisar. Subirlas es un cambio declarado, no algo que pase solo.

FROM composer:2 AS vendor
WORKDIR /app
# Esta etapa no ejecuta el código: sólo resuelve el autoloader. El driver se compila en la
# imagen final, que es la que habla con PostgreSQL.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist \
        --optimize-autoloader --ignore-platform-req=ext-pdo_pgsql

FROM php:8.4-fpm-alpine AS runtime

# `pdo_pgsql` no viene en la imagen oficial de PHP: se compila aquí y las herramientas de
# compilación se van en la misma capa. `opcache` es el que evita recompilar en cada
# petición. `openssl` (binario) es la verificación externa del sello: ver la cabecera.
RUN apk add --no-cache libpq openssl \
 && apk add --no-cache --virtual .build $PHPIZE_DEPS postgresql-dev \
 && docker-php-ext-install -j"$(nproc)" pdo_pgsql opcache \
 && apk del .build

WORKDIR /app

COPY --from=vendor /app/vendor ./vendor
COPY composer.json composer.lock ./
COPY src ./src
COPY db ./db
COPY public ./public
COPY bin ./bin
COPY deploy/php ./deploy/php
COPY deploy/php/php.ini /usr/local/etc/php/conf.d/zz-openclockin.ini
COPY deploy/php/www.conf /usr/local/etc/php-fpm.d/zz-openclockin.conf

# El proceso no corre como root. El maestro de php-fpm y sus hijos usan el mismo usuario
# (el pool no declara `user`/`group`: cuando el maestro no es root, esas directivas no se
# pueden aplicar), así que necesita poder escribir su pid y su log.
RUN chmod 0555 /app/deploy/php/entrypoint.sh /app/deploy/php/bootstrap.php /app/deploy/php/healthcheck.php \
 && chmod -R a-w /app \
 && addgroup -g 10001 -S openclockin \
 && adduser -u 10001 -S -G openclockin -h /home/openclockin openclockin \
 && mkdir -p /usr/local/var/run /usr/local/var/log \
 && chown -R openclockin:openclockin /usr/local/var/run /usr/local/var/log
USER openclockin

EXPOSE 9000

# `entrypoint.sh` deja la base migrada (sólo si hacía falta) y levanta php-fpm.
ENTRYPOINT ["/app/deploy/php/entrypoint.sh"]
CMD ["php-fpm", "--nodaemonize"]
