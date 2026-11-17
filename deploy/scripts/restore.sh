#!/usr/bin/env sh
# Memulihkan database dari berkas cadangan (hasil backup.sh). MENIMPA database yang sedang berjalan.
#
#   deploy/scripts/restore.sh backups/db-20261117T020000Z.dump.enc
#   deploy/scripts/restore.sh backups/storage-20261117T020000Z.tar.gz.enc --storage
#
# Latih prosedur ini secara berkala di server uji; cadangan yang belum pernah dipulihkan belum teruji.
set -eu

FILE="${1:?pemakaian: restore.sh <berkas cadangan> [--storage]}"
MODE="${2:-db}"

cd "$(dirname "$0")/.."
# shellcheck disable=SC1091
set -a; . ./.env; set +a

[ -f "$FILE" ] || { echo "Berkas tidak ditemukan: $FILE" >&2; exit 1; }

printf "Ini akan MENIMPA data produksi (%s). Ketik 'ya' untuk lanjut: " "$MODE"
read -r answer
[ "$answer" = "ya" ] || { echo "Dibatalkan."; exit 1; }

decrypt() {
    case "$FILE" in
        *.enc) openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass env:BACKUP_PASSPHRASE < "$FILE" ;;
        *) cat "$FILE" ;;
    esac
}

if [ "$MODE" = "--storage" ]; then
    echo "==> memulihkan storage"
    decrypt | docker compose exec -T app tar -C /var/www/html -xzf -
else
    echo "==> menghentikan layanan yang memakai database"
    docker compose stop web worker scheduler app
    echo "==> pg_restore"
    decrypt | docker compose exec -T postgres pg_restore -U "$DB_USERNAME" -d "$DB_DATABASE" --clean --if-exists --no-owner
    echo "==> menaikkan layanan"
    docker compose up -d
fi
echo "==> selesai"
