#!/bin/sh
# Builds PHP from a release tarball into /usr/local, with the extensions every test image needs.
# Usage: build-php.sh <tarball-url> <sha256> [extra configure flags...]
set -eu

url="$1"
sha256="$2"
shift 2

apt-get update
apt-get install -y --no-install-recommends \
    ca-certificates curl build-essential pkg-config autoconf bison re2c \
    libxml2-dev libssl-dev libcurl4-openssl-dev libsqlite3-dev zlib1g-dev libicu-dev
rm -rf /var/lib/apt/lists/*

mkdir -p /usr/src/php
cd /usr/src/php
curl -fsSL "$url" -o php.tar.gz
echo "${sha256}  php.tar.gz" | sha256sum -c -
tar xzf php.tar.gz --strip-components=1

./configure \
    --prefix=/usr/local \
    --with-config-file-path=/usr/local/etc/php \
    --with-config-file-scan-dir=/usr/local/etc/php/conf.d \
    --enable-cli --enable-mbstring --disable-mbregex --enable-intl --enable-posix \
    --with-openssl --with-curl --with-zlib --with-iconv --with-pdo-sqlite --with-sqlite3 \
    "$@"
make -j"$(nproc)"
make install
mkdir -p /usr/local/etc/php/conf.d

cd /
rm -rf /usr/src/php
