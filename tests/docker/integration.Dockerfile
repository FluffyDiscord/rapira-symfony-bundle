# End-to-end integration image: a minimal Symfony app that uses the bundle, served by the
# pinned Rapira binary over a ZTS PHP-embed library built from source on Debian trixie (the OS
# and PHP version the nightly binary is built against). Extensions are trimmed to what this test app needs.
#
# Build context is the bundle repo root.

ARG DEBIAN_IMAGE=debian:trixie-slim@sha256:f6b08b09a05725f9431502d3b5714f5c4576e82c1a84fa1debe0c24a7e0c3ec4

# --- Build the PHP embed library + CLI from source ---
FROM ${DEBIAN_IMAGE} AS php-build

ARG PHP_VERSION=8.5.13
ARG PHP_SHA256=3aeb20a7e667e197929747f76047409196f91f0172357439319cba344df8b3e1

RUN apt-get update && apt-get install -y --no-install-recommends \
        ca-certificates curl build-essential pkg-config autoconf bison re2c \
        libxml2-dev libssl-dev libcurl4-openssl-dev libsqlite3-dev libonig-dev zlib1g-dev libicu-dev libpq-dev \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /usr/src/php
RUN curl -fsSL "https://www.php.net/distributions/php-${PHP_VERSION}.tar.gz" -o php.tar.gz \
    && echo "${PHP_SHA256}  php.tar.gz" | sha256sum -c - \
    && tar xzf php.tar.gz --strip-components=1 \
    && rm php.tar.gz

RUN ./configure \
        --prefix=/usr/local \
        --with-config-file-path=/usr/local/etc/php \
        --with-config-file-scan-dir=/usr/local/etc/php/conf.d \
        --enable-embed=shared --enable-zts --disable-zend-signals --enable-cli --enable-opcache \
        --enable-session --enable-mbstring --enable-tokenizer --enable-ctype \
        --enable-filter --enable-fileinfo --enable-phar --enable-posix --enable-pcntl \
        --with-openssl --with-curl --with-zlib --with-pcre-jit --with-iconv \
        --enable-dom --enable-xml --enable-simplexml --enable-xmlreader --enable-xmlwriter \
        --enable-intl --with-pdo-sqlite --with-sqlite3 --with-pdo-pgsql --with-pdo-mysql \
    && make -j"$(nproc)" && make install \
    && mkdir -p /usr/local/etc/php/conf.d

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
        libxml2 libssl3t64 libcurl4t64 libsqlite3-0 libonig5 zlib1g libicu76 libpq5 ca-certificates git unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=php-build /usr/local/ /usr/local/
COPY --from=ghcr.io/rapira-rs/rapira:nightly-php8.5@sha256:f91d40b1357bb6aea416229733739d4afea62012939753f116d365a3a55f5353 /usr/local/bin/rapira /usr/local/bin/rapira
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
