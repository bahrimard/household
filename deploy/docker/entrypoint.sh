#!/bin/sh
# Entrypoint produksi: siapkan direktori runtime lalu cache konfigurasi sebelum menjalankan proses utama.
set -e
cd /var/www/html

mkdir -p storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache

if [ "${APP_ENV:-production}" = "production" ] && [ "${RUN_OPTIMIZE:-1}" = "1" ]; then
    if [ -z "${APP_KEY:-}" ]; then
        echo "APP_KEY kosong. Isi APP_KEY di deploy/.env (php artisan key:generate --show)." >&2
        exit 1
    fi
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
    php artisan event:cache
fi

exec "$@"
