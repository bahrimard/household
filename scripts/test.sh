#!/usr/bin/env sh
# Menjalankan tes terhadap database terpisah household_test_<suffix> agar beberapa proses tes
# (atau beberapa pengembang/agen) tidak saling menimpa data RefreshDatabase.
#
# Pemakaian: scripts/test.sh <suffix> [argumen artisan test...]
#   scripts/test.sh acct --filter=Accounting
#   scripts/test.sh main              # semua tes
set -e
suffix="${1:?pemakaian: scripts/test.sh <suffix> [argumen...]}"
shift
export MSYS_NO_PATHCONV=1
db="household_test_${suffix}"
config="phpunit.${suffix}.xml"

docker compose up -d postgres redis >/dev/null
docker compose exec -T postgres psql -U household -d postgres -tAc "SELECT 1 FROM pg_database WHERE datname='${db}'" | grep -q 1 \
  || docker compose exec -T postgres psql -U household -d postgres -c "CREATE DATABASE ${db}" >/dev/null

sed "s/value=\"household_test\"/value=\"${db}\"/" phpunit.xml > "${config}"
trap 'rm -f "${config}"' EXIT
docker compose run --rm app php artisan test --configuration="${config}" "$@"
