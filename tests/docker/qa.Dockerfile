# QA image for the bundle: the lowest PHP the bundle allows, built from source with the
# extensions Symfony/PHPUnit need, composer, and the bundle's dependencies baked in. Source is
# mounted at run time so analysis and tests run against the working tree without a rebuild.
#
# Build context is the bundle repo root.

FROM debian:trixie-slim@sha256:f6b08b09a05725f9431502d3b5714f5c4576e82c1a84fa1debe0c24a7e0c3ec4

ARG PHP_URL=https://downloads.php.net/~calvinb/php-8.4.29RC1.tar.gz
ARG PHP_SHA256=2650573acb6e48bdf4889d9020c457d54c0ff6c09a5a3b4a98c19d7dd4fd2fb3

RUN apt-get update && apt-get install -y --no-install-recommends git unzip libzip-dev libsodium-dev \
    && rm -rf /var/lib/apt/lists/*

COPY tests/docker/build-php.sh /usr/local/bin/build-php.sh
RUN build-php.sh "${PHP_URL}" "${PHP_SHA256}" --with-zip --with-sodium && php -v

COPY --from=composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json composer.lock ./
# jcupitt/vips (dev-only, for Mago) declares ext-ffi; the analyser only needs the class files.
RUN composer install --no-interaction --no-progress --ignore-platform-req=ext-ffi
# @invariant Mago's first run downloads its binary, so it runs here to keep QA offline.
# Its wrapper loads Composer's autoloader, which requires this polyfill.
COPY src/Resources/services_resetter_polyfill.php src/Resources/
RUN php vendor/bin/mago --version
