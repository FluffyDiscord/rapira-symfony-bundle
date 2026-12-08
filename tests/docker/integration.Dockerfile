# End-to-end integration image: a minimal Symfony app that uses the bundle, served by the
# pinned Rapira binary over a thread-safe (ZTS) PHP-embed library built from source on Debian
# trixie (the OS the Rapira binary is built against). Extensions are trimmed to what this test
# app needs.
#
# Build context is the bundle repo root.

ARG DEBIAN_IMAGE=debian:trixie-slim@sha256:f6b08b09a05725f9431502d3b5714f5c4576e82c1a84fa1debe0c24a7e0c3ec4

# --- Build the PHP embed library + CLI from source ---
FROM ${DEBIAN_IMAGE} AS php-build

ARG PHP_URL=https://downloads.php.net/~daniels/php-8.5.14RC1.tar.gz
ARG PHP_SHA256=a9964e5fbd0e0ae9d3824d3b3eacd81a48ab39b187970c55c2a33bdf707b8e60

RUN apt-get update && apt-get install -y --no-install-recommends libpq-dev \
    && rm -rf /var/lib/apt/lists/*

COPY tests/docker/build-php.sh /usr/local/bin/build-php.sh
RUN build-php.sh "${PHP_URL}" "${PHP_SHA256}" \
        --enable-zts --disable-zend-signals --enable-embed=shared --enable-opcache \
        --enable-pcntl --with-pcre-jit --with-pdo-pgsql --with-pdo-mysql

# --- Generate the test app's protobuf message classes and descriptor set ---
FROM ${DEBIAN_IMAGE} AS proto-build

RUN apt-get update && apt-get install -y --no-install-recommends protobuf-compiler \
    && rm -rf /var/lib/apt/lists/*

COPY tests/docker/app/proto /proto
RUN mkdir /out \
    && protoc --php_out=/out --include_imports --descriptor_set_out=/out/echo.binpb -I /proto /proto/echo/v1/echo.proto

# --- Assemble the runtime with the Rapira binary and the app ---
FROM ${DEBIAN_IMAGE} AS runtime

RUN apt-get update && apt-get install -y --no-install-recommends \
        libxml2 libssl3t64 libcurl4t64 libsqlite3-0 zlib1g libicu76 libpq5 ca-certificates git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=php-build /usr/local/ /usr/local/
COPY --from=ghcr.io/rapira-rs/rapira:0.11.0-php8.5@sha256:2bbec0bedec2c1cb8f6f655f9c6f41501ab5daa0daf025705b5a17265c99c67d /usr/local/bin/rapira /usr/local/bin/rapira
COPY --from=composer:2@sha256:b6dcd72ca98fa19d0e5b8476de179859704891fad06dd9e0b96833d4c430a5fc /usr/bin/composer /usr/bin/composer

RUN printf 'opcache.enable=1\nopcache.enable_cli=1\nopcache.jit=disable\nopcache.jit_buffer_size=0\nmemory_limit=256M\nvariables_order = "EGPCS"\n' > /usr/local/etc/php/php.ini \
    && rapira --version && php -v

RUN groupadd --gid 1000 app && useradd --uid 1000 --gid 1000 --create-home app

COPY composer.json /bundle/composer.json
COPY src /bundle/src
COPY config /bundle/config
COPY tests/docker/app /app
COPY --from=proto-build /out/App/Grpc/Message /app/src/Grpc/Message
COPY --from=proto-build /out/echo.binpb /app/proto/echo.binpb

WORKDIR /app
RUN composer install --no-interaction --no-progress --no-dev \
    && APP_ENV=prod php bin/console cache:warmup \
    && APP_ENV=db php bin/console cache:warmup \
    && APP_ENV=db_advisory php bin/console cache:warmup

COPY tests/docker/integration-entrypoint.sh /usr/local/bin/integration-entrypoint.sh
RUN chmod +x /usr/local/bin/integration-entrypoint.sh \
    && chown -R app:app /app \
    && chown app:app /usr/local/etc/php/conf.d

USER app
EXPOSE 8000
ENTRYPOINT ["/usr/local/bin/integration-entrypoint.sh"]
