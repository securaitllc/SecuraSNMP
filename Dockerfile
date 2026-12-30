# The released interface, taken from its published image and served next to the new
# one (see routes/web.php). Raise the tag only when the old interface is retired.
ARG CLASSIC_UI=ghcr.io/securaitllc/securasnmp:v0.12.69
FROM ${CLASSIC_UI} AS classic-ui

# ---- PHP dependencies ----
# ProjectDiscovery tools built from their release tags on the current Go toolchain, with
# the network/crypto modules raised to patched versions. The upstream release binaries
# lag Go security releases (v2.17.0 shipped on go1.26.0). Sources are pinned to the
# tag's commit and checked after the clone; module versions are exact, and every module
# download is verified against the Go checksum database. Bump SHAs and versions together.
FROM golang:1.26-bookworm AS pdtools
RUN set -eux; export CGO_ENABLED=0 GOFLAGS=-trimpath; \
    git clone -q --depth 1 -b v2.17.0 https://github.com/projectdiscovery/subfinder /src/sf; cd /src/sf; \
    test "$(git rev-parse HEAD)" = c97f25802892093060f0fc424bfc3f39e273693a; \
    go get golang.org/x/net@v0.65.0 golang.org/x/crypto@v0.62.0 golang.org/x/text@v0.45.0 github.com/klauspost/compress@v1.21.0; go mod tidy; \
    go build -ldflags "-s -w" -o /out/subfinder ./cmd/subfinder

FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# Ignore platform reqs here: the composer image lacks ext-gd/ext-zip that
# phpspreadsheet declares; the runtime stage installs them.
RUN composer install --no-dev --no-scripts --no-interaction --prefer-dist --optimize-autoloader --ignore-platform-reqs

# ---- Frontend assets ----
FROM node:22 AS assets
# bun installs from bun.lock (the audited lockfile, overrides applied); node stays
# the runtime for vite/tsx.
COPY --from=oven/bun:1.3.13 /usr/local/bin/bun /usr/local/bin/bun
WORKDIR /app
COPY package.json bun.lock ./
RUN bun install --frozen-lockfile --ignore-scripts
COPY . .
# icons.css is generated (gitignored) and normally produced by the postinstall
# script, which --ignore-scripts skips. Generate it explicitly before the build
# so a clean checkout (CI) has it — otherwise vite can't resolve ./icons.css.
RUN bun run build:icons && NODUS_BUILD_DIR=build-next bun run build

# ---- Runtime ----
# php-fpm (not -cli) so the web tier is a concurrent worker pool behind nginx —
# the previous `php artisan serve` was single-threaded and serialized every
# concurrent request. The fpm image still ships the `php` CLI the pollers use.
FROM php:8.4.29-fpm-bookworm
# apt-get upgrade applies Debian security fixes released after the base image was built.
RUN apt-get update && apt-get upgrade -y && apt-get install -y --no-install-recommends iputils-ping traceroute mtr-tiny snmp snmptrapd \
    nginx curl libzip-dev libpng-dev \
    netbase whois dnsutils openssl unzip \
    && rm -rf /var/lib/apt/lists/*
# netbase ships /etc/services (whois 43/tcp nicname). php-fpm (debian-slim) omits
# it, so whois fails with "getaddrinfo(...): Servname not supported for ai_socktype"
# — the OSINT whois lookup returned nothing on prod until this was added.
# OSINT tool: whois + dig (dnsutils) + openssl power domain enrichment; subfinder
# (ProjectDiscovery) adds subdomain enumeration on top of crt.sh's HTTP lookup.
# Built from source in the pdtools stage (see the top of this file).
COPY --from=pdtools /out/subfinder /usr/local/bin/subfinder
# pdo_mysql for the DB; zip + gd are required by phpspreadsheet (xlsx export);
# pcntl lets queue:work handle signals cleanly; redis (pecl) backs cache/session/queue.
RUN docker-php-ext-install pdo_mysql zip gd pcntl bcmath \
    && pecl install redis \
    && docker-php-ext-enable redis
WORKDIR /var/www/html
COPY . .
COPY --from=vendor /app/vendor ./vendor
COPY --from=classic-ui /var/www/html/public/build ./public/build
# The version the classic bundle was built from, so /api/version can answer it its own
# number (its baked-in update check would otherwise ask for a reload forever).
COPY --from=classic-ui /var/www/html/VERSION ./CLASSIC_VERSION
COPY --from=assets /app/public/build-next ./public/build-next
COPY docker/snmptrapd.conf /etc/snmp/snmptrapd.conf
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-fpm-pool.conf /usr/local/etc/php-fpm.d/zz-nodus.conf
# Loaded by both php-fpm and the CLI. The base image ships no php.ini, so without
# this every poller ran on PHP's 128M default — see docker/php.ini.
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-nodus.ini
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh docker/trap-handler.sh
EXPOSE 8000
EXPOSE 162/udp
ENTRYPOINT ["/entrypoint.sh"]
