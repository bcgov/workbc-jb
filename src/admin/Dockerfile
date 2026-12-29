# ── Front-end build stage ────────────────────────────────────────
# The React app is built by Vite into /app/public/app (see frontend/vite.config.ts).
FROM node:22-bookworm-slim AS frontend

WORKDIR /app/frontend
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

# ── Composer stage ───────────────────────────────────────────────
FROM php:8.3.38-cli-bookworm AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends libpq-dev libzip-dev unzip \
    && docker-php-ext-install pdo_pgsql zip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
COPY composer.json ./
RUN composer install --no-dev --no-interaction --optimize-autoloader --prefer-dist
COPY src/ src/
COPY resources/ resources/
COPY public/index.php public/index.php

# ── Runtime stage ────────────────────────────────────────────────
FROM php:8.3.38-apache-bookworm

# libpq5 and libzip4 are named explicitly so they survive the --auto-remove of the -dev packages.
# zip is needed for the Excel exports. tzdata is (re)installed so the OS zoneinfo is bookworm's
# 2026b-0+deb12u1 or newer; 2026b is the release that encodes B.C.'s permanent UTC-7 from 2026-11-01.
# apt-get upgrade applies the Debian security updates (Apache included) published since the base
# image was built; a pinned PHP patch tag is no longer rebuilt once the next PHP release is out.
# --force-confold keeps the image's own config files if an updated package ships a new default.
RUN apt-get update \
    && apt-get upgrade -y -o Dpkg::Options::=--force-confold \
    && apt-get install -y --no-install-recommends libpq5 libpq-dev libzip4 libzip-dev tzdata \
    && docker-php-ext-install pdo_pgsql zip \
    && apt-get purge -y --auto-remove libpq-dev libzip-dev \
    && rm -rf /var/lib/apt/lists/* \
    && ln -snf /usr/share/zoneinfo/America/Vancouver /etc/localtime \
    && echo "America/Vancouver" > /etc/timezone
# PHP ignores the OS tzdata and ships its own copy; every 8.3.x release (8.3.38 included)
# bundles 2026a, which predates B.C.'s move to permanent UTC-7 (tzdata 2026b, effective
# 2026-11-01 02:00). The PECL timezonedb extension replaces the bundled copy so
# America/Vancouver stays -07. 2026.6 = tzdata 2026f.
RUN pecl install timezonedb-2026.6 \
    && docker-php-ext-enable timezonedb \
    && rm -rf /tmp/pear
ENV TZ=America/Vancouver

# Apache listens on 8080 (same port as the .NET admin) and sends every path that is not a
# file under public/ to the front controller.
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache-server.conf /etc/apache2/conf-available/zz-admin.conf
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && a2enconf zz-admin \
    && a2enmod headers

WORKDIR /app
COPY --from=build /app/vendor vendor/
COPY --from=build /app/src src/
COPY --from=build /app/resources resources/
COPY --from=build /app/public public/
COPY --from=frontend /app/public/app public/app/
COPY php.ini /usr/local/etc/php/conf.d/php.ini

EXPOSE 8080
