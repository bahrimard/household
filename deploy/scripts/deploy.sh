#!/usr/bin/env sh
# Deploy / pembaruan aplikasi di host produksi.
#
#   deploy/scripts/deploy.sh            # build image, migrasi, restart
#   deploy/scripts/deploy.sh --no-pull  # lewati git pull (pakai kode di working tree)
#
# Urutan: cadangan database -> build -> migrasi (sekali, sebelum app baru melayani) -> naikkan layanan -> cek kesehatan.
set -eu

cd "$(dirname "$0")/.."          # folder deploy/
ROOT="$(cd .. && pwd)"

if [ ! -f .env ]; then
    echo "deploy/.env belum ada. Salin dari env.example lalu isi." >&2
    exit 1
fi
# shellcheck disable=SC1091
set -a; . ./.env; set +a
: "${APP_KEY:?APP_KEY kosong di deploy/.env}"

if [ "${1:-}" != "--no-pull" ]; then
    echo "==> git pull"
    git -C "$ROOT" pull --ff-only
fi

COMPOSE="docker compose"
export APP_TAG="${APP_TAG:-$(git -C "$ROOT" rev-parse --short HEAD 2>/dev/null || echo latest)}"
echo "==> versi image: $APP_TAG"

if $COMPOSE ps --status running postgres 2>/dev/null | grep -q postgres; then
    echo "==> cadangan database sebelum migrasi"
    sh scripts/backup.sh --db-only
fi

echo "==> build image"
$COMPOSE build

echo "==> naikkan database dan redis"
$COMPOSE up -d postgres redis

echo "==> migrasi database"
$COMPOSE --profile tools run --rm migrate

echo "==> data acuan wilayah (dilewati bila snapshot tidak berubah) dan pengisian alamat lama"
$COMPOSE --profile tools run --rm migrate php artisan reference:import-regions --if-changed
$COMPOSE --profile tools run --rm migrate php artisan family:backfill-household-regions

echo "==> naikkan seluruh layanan"
$COMPOSE up -d --remove-orphans

echo "==> cek kesehatan (https://$APP_DOMAIN/health)"
i=0
until curl -fsS --max-time 5 "https://$APP_DOMAIN/health" >/dev/null 2>&1 || curl -fsSk --max-time 5 "https://localhost/health" -H "Host: $APP_DOMAIN" >/dev/null 2>&1; do
    i=$((i + 1))
    if [ "$i" -ge 24 ]; then
        echo "Aplikasi belum sehat setelah 2 menit. Lihat: docker compose logs --tail=100 app web" >&2
        exit 1
    fi
    sleep 5
done
echo "==> selesai. Rollback: APP_TAG=<tag lama> docker compose up -d (image lama masih ada), lalu pulihkan DB bila migrasi tidak kompatibel."
