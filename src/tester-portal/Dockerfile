# ── Composer stage ───────────────────────────────────────────────
FROM php:8.3.37-cli-bookworm AS build

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

WORKDIR /app
# The pre-autoload-dump script in composer.json strips the AWS SDK down to WAFV2 + STS.
COPY composer.json composer.lock ./
RUN composer install --no-dev --no-interaction --optimize-autoloader --prefer-dist
COPY src/ src/
COPY public/ public/

# ── Runtime stage ────────────────────────────────────────────────
# Everything the portal needs (curl, openssl, sodium, simplexml) is compiled into the official image.
FROM php:8.3.37-apache-bookworm

# Apache listens on 8080 and sends every path to the front controller.
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
COPY docker/apache-server.conf /etc/apache2/conf-available/zz-tester-portal.conf
RUN sed -i 's/^Listen 80$/Listen 8080/' /etc/apache2/ports.conf \
    && a2enconf zz-tester-portal

WORKDIR /app
COPY --from=build /app/vendor vendor/
COPY --from=build /app/src src/
COPY --from=build /app/public public/
COPY php.ini /usr/local/etc/php/conf.d/php.ini

EXPOSE 8080
