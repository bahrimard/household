#!/usr/bin/env sh
# Cadangan database (pg_dump format custom) dan volume `storage` (berkas terenkripsi, wasiat, dokumen),
# dienkripsi dengan BACKUP_PASSPHRASE bila diisi. Hasil di deploy/backups/, dibersihkan setelah BACKUP_KEEP_DAYS hari.
#
#   deploy/scripts/backup.sh             # database + storage
#   deploy/scripts/backup.sh --db-only
#
# Jadwalkan lewat cron host, mis. tiap hari 02:00:
#   0 2 * * * /opt/household/deploy/scripts/backup.sh >> /var/log/household-backup.log 2>&1
#
# PENTING: cadangan harus DISALIN keluar dari host ini (objek storage lain / server lain), dan APP_KEY harus
# disimpan terpisah. Cadangan yang hanya ada di host yang sama bukan cadangan.
set -eu

cd "$(dirname "$0")/.."
# shellcheck disable=SC1091
set -a; . ./.env; set +a

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
DIR="backups"
mkdir -p "$DIR"
umask 077

encrypt() {
    if [ -n "${BACKUP_PASSPHRASE:-}" ]; then
        openssl enc -aes-256-cbc -pbkdf2 -iter 200000 -salt -pass env:BACKUP_PASSPHRASE
    else
        cat
    fi
}
EXT=""
[ -n "${BACKUP_PASSPHRASE:-}" ] && EXT=".enc"

echo "==> pg_dump -> $DIR/db-$STAMP.dump$EXT"
docker compose exec -T postgres pg_dump -U "$DB_USERNAME" -d "$DB_DATABASE" -Fc | encrypt > "$DIR/db-$STAMP.dump$EXT"

if [ "${1:-}" != "--db-only" ]; then
    echo "==> storage -> $DIR/storage-$STAMP.tar.gz$EXT"
    docker compose exec -T app tar -C /var/www/html -czf - storage/app | encrypt > "$DIR/storage-$STAMP.tar.gz$EXT"
fi

echo "==> hapus cadangan lebih dari ${BACKUP_KEEP_DAYS:-14} hari"
find "$DIR" -type f \( -name 'db-*' -o -name 'storage-*' \) -mtime "+${BACKUP_KEEP_DAYS:-14}" -delete

echo "==> selesai:"
ls -lh "$DIR" | tail -n 6
