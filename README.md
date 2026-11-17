# Family Household Management Platform

Aplikasi terpadu untuk mengelola rumah tangga dan keluarga: keuangan (double-entry), aset dan penyusutan, relasi keluarga, agenda, arsip media, komunikasi, wasiat/legacy, dan keselamatan keluarga. Spesifikasi: PRD v1.0.

- Arsitektur: **modular monolith** (Laravel 13 / PHP 8.4 / PostgreSQL 17). Lihat [docs/adr](docs/adr).
- UI: Blade + Alpine.js + Tailwind (Bahasa Indonesia), PWA.

## Menjalankan (Docker)

```bash
cp .env.example .env
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan key:generate
docker compose exec app php artisan migrate
docker compose run --rm node sh -c "npm install && npm run build"
```

Aplikasi di http://localhost:8080, email uji di http://localhost:8025 (Mailpit), konsol MinIO di http://localhost:9001.

## Tes dan mutu kode

```bash
docker compose run --rm app php artisan test          # unit, feature, arsitektur (DB household_test)
docker compose run --rm app vendor/bin/pint --test    # gaya kode
docker compose run --rm app vendor/bin/phpstan analyse
```

## Struktur

`app/Modules/<Modul>` berisi `Contracts`, `Events`, `Data` (publik) serta `Domain`, `Application`, `Infrastructure`, `Http`, `Database/migrations`, `Resources/views`, `routes`. Aturan batas modul dijaga `tests/Architecture`.

Deploy produksi: [deploy/README.md](deploy/README.md).

Panduan kontributor dan konvensi: [CLAUDE.md](CLAUDE.md).
