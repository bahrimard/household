# syntax=docker/dockerfile:1
#
# Image produksi (build dari root repo: `docker build -f deploy/Dockerfile --target app .`).
# Tahap: vendor (composer, tanpa dev) -> assets (vite) -> app (php-fpm) -> web (caddy + aset statis).

# ---------- vendor ----------
FROM composer:2 AS vendor
WORKDIR /app
COPY composer.json composer.lock ./
# Ekstensi PHP dicek di image akhir, bukan di tahap ini.
RUN composer install --no-dev --no-scripts --no-autoloader --prefer-dist --no-interaction --ignore-platform-reqs
COPY . .
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev --no-scripts --ignore-platform-reqs

# ---------- assets ----------
FROM node:22-alpine AS assets
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY vite.config.js ./
COPY resources ./resources
COPY public ./public
# Tailwind memindai view tiap modul dan view paginasi bawaan framework.
COPY app/Modules ./app/Modules
COPY --from=vendor /app/vendor/laravel/framework/src/Illuminate/Pagination/resources ./vendor/laravel/framework/src/Illuminate/Pagination/resources
RUN mkdir -p storage/framework/views && npm run build

# ---------- app (php-fpm) ----------
FROM php:8.4-fpm-bookworm AS app

COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_pgsql pgsql redis gd zip intl bcmath pcntl opcache exif sodium \
    && apt-get update && apt-get install -y --no-install-recommends procps \
    && rm -rf /var/lib/apt/lists/*

COPY deploy/php/php.ini /usr/local/etc/php/conf.d/zz-household.ini
COPY deploy/php/www.conf /usr/local/etc/php-fpm.d/zz-household.conf

WORKDIR /var/www/html
COPY --chown=www-data:www-data . .
COPY --from=vendor --chown=www-data:www-data /app/vendor ./vendor
COPY --from=assets --chown=www-data:www-data /app/public/build ./public/build
COPY --chmod=0755 deploy/docker/entrypoint.sh /usr/local/bin/entrypoint

RUN mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache \
    && rm -rf tests docs deploy docker .github node_modules \
    && LOG_CHANNEL=stderr php artisan package:discover --ansi \
    && chown -R www-data:www-data storage bootstrap/cache \
    && chmod -R ug+rwX storage bootstrap/cache

USER www-data
ENTRYPOINT ["entrypoint"]
CMD ["php-fpm"]
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 CMD pgrep -x php-fpm > /dev/null || exit 1

# ---------- web (caddy: TLS otomatis + berkas statis, meneruskan PHP ke app:9000) ----------
FROM caddy:2-alpine AS web
COPY deploy/caddy/Caddyfile /etc/caddy/Caddyfile
COPY --from=app /var/www/html/public /var/www/html/public
