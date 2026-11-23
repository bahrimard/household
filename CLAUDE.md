# Panduan pengembangan: Family Household Management Platform

Modular monolith Laravel 13 / PHP 8.4 / PostgreSQL 17. Spesifikasi produk: PRD v1.0 (`C:\Users\mardi\Downloads\Telegram Desktop\Family-Household-Management-PRD-v1.0.md`). Keputusan arsitektur: `docs/adr/`. Baca ADR-0001 sebelum menambah kode.

## Menjalankan perintah (semua lewat Docker; PHP tidak terpasang di mesin)

```bash
docker compose run --rm app php artisan test                       # semua tes
docker compose run --rm app php artisan test --filter=NamaTes      # satu tes
docker compose run --rm app vendor/bin/pint                        # rapikan gaya kode
docker compose run --rm app vendor/bin/phpstan analyse             # analisis statis
docker compose run --rm app php artisan migrate:fresh              # reset DB dev (database "household")
```
Tes memakai database terpisah `household_test` (dipaksa oleh `phpunit.xml`). Di Git Bash tambahkan `export MSYS_NO_PATHCONV=1`.

## Struktur modul

```
app/Modules/<Modul>/
  <Modul>ServiceProvider.php   # extends App\Shared\Support\ModuleProvider (ditemukan otomatis)
  Contracts/ Events/ Data/     # PUBLIK: satu-satunya yang boleh dipakai modul lain
  Domain/                      # aturan murni, TANPA Illuminate\*
  Application/                 # use case + transaksi DB
  Infrastructure/              # Eloquent/adapter implementasi kontrak
  Models/                      # internal modul
  Http/Controllers, Http/Middleware, Http/Requests
  Database/migrations/         # dimuat otomatis
  Resources/views/             # namespace view: strtolower(modul), mis. view('accounting::transactions.index')
  routes/web.php, routes/api.php   # api otomatis berprefiks /api/v1
```
`tests/Architecture/ModuleBoundaryTest.php` WAJIB hijau: modul lain hanya boleh mengimpor `Contracts`, `Events`, `Data` sebuah modul. Jangan memakai Model/Service modul lain; buat kontrak baca di modul pemilik. Jangan melonggarkan tes itu.

## Fondasi yang sudah tersedia (pakai, jangan tulis ulang)

- **Shared**: `App\Shared\Domain\{Money, Decimal, DataClassification, DomainRuleViolation}`, `Support\{Format, NavRegistry, DashboardWidget, ModuleProvider}`.
  - Uang: SELALU string desimal (`Decimal`/`Money`, bcmath), kolom `numeric(20,4)`, mata uang ISO 4217. Dilarang `float`.
  - `DomainRuleViolation` = pelanggaran aturan bisnis yang aman ditampilkan (web: kembali dengan error; API: 422).
- **Audit**: `App\Modules\Audit\Contracts\Auditor` → `record(action, householdId, subjectType, subjectId, metadata, userId)` dan `fileAccess(...)`. Catat setiap aksi sensitif. Jangan menaruh rahasia/isi catatan di metadata. Tabel append-only; fungsi SQL `forbid_mutation()` dapat dipasang sebagai trigger BEFORE UPDATE OR DELETE untuk tabel append-only lain.
- **Otorisasi (server-side, deny by default)**: `App\Modules\Access\Contracts\Authorizer` + `Data\ResourceContext`; trait `Access\Contracts\AuthorizesResources` untuk controller (`$this->authorizeFor('finance.view', ResourceContext::household($id))`).
  - Daftarkan izin modul di migrasi modul: `PermissionSeeder::grant('finance.view', 'deskripsi', ['owner','admin','member'])`. Peran bawaan: owner, admin, member, child, external.
  - Konvensi nama izin `modul.aksi`; akhiran `.view`/`.read` = baca. Berbagi eksplisit (`SharingPolicies`) tidak pernah memberi izin yang berakhiran `.manage .delete .share .invite .approve .post`.
  - Data privat/sangat sensitif: `ResourceContext::resource(type, id, householdId, ownerPersonId, DataClassification::Private|HighlySensitive)` → hanya pemilik (person), bukan peran owner/admin.
  - Setiap endpoint (web DAN API) wajib memanggil Authorizer; jangan mengandalkan menu tersembunyi. Cegah IDOR: selalu cek resource milik rumah tangga aktif (`where household_id = ...`) lalu otorisasi.
- **Rumah tangga aktif**: `Family\Contracts\CurrentHousehold` (`requireId()`), middleware group `household` (web: `auth, verified, household.ensure`) dan `household.api` (`auth:sanctum, verified, ...`; konteks via header `X-Household-Id`).
- **Family contracts**: `MembershipLookup`, `HouseholdDirectory`, `PersonDirectory` (+ `Data\HouseholdView/PersonView`), event `HouseholdCreated` (modul lain mendengarkan untuk menyiapkan data awal), `MemberJoined`, `MemberRemoved`.
- **Identity contracts**: `UserDirectory`, `PersonalDataExporter` (tag `personal-data-exporter`; daftarkan agar ekspor data pengguna mencakup modul Anda), event `UserAnonymized` (hapus/anonimkan data pribadi Anda).
- **Data acuan (modul Reference, ADR-0004)**: JANGAN mengetik ulang negara, mata uang, zona waktu, bahasa, jenis kelamin, atau wilayah sebagai teks bebas/enum. Pakai kontrak `Reference\Contracts\{RegionDirectory, ReferenceLookup}` (`countries()`, `currencies()`, `timezones()`, `valueOptions('gender')`, `RegionDirectory::path/search/isValidSelection`). Alamat Indonesia: simpan kode wilayah Kemendagri (`province_code`, `regency_code`, `district_code`, `village_code`, FK ke `ref_regions.code`) dan pakai `@include('reference::partials.region-picker')` + `reference::partials.timezone-select`. Data resmi hanya diubah lewat `reference:sync` / `reference:import-regions` (bukan UI); satuan yang hilang dinonaktifkan, tidak dihapus. Izin baca: `reference.view`. Kode pos per kelurahan/desa: kontrak `PostalCodeDirectory::forVillage`, tabel `ref_postal_codes` (kosong sampai diimpor lewat `reference:import-postal-codes --file=`; data Pos Indonesia ada di `database/data/kodepos/`, metode dan batasnya di `docs/data-kode-pos.md`), endpoint `/reference/regions/{code}/postal-codes` (juga di `/api/v1`) dan pencarian terbalik `/reference/postal-codes/{postal}` (5 digit; kelurahan beserta rantai wilayah; `PostalCodeDirectory::villagesFor`), dan partial `reference::partials.postal-code-field` (dipasangkan dengan region-picker).
- **Navigasi**: `$this->app->make(NavRegistry::class)->add('finance', 'Keuangan', 'finance.index', 30, 'finance.view', 'finance.*')` di `bootModule()`. Urutan menu: 10 Dashboard, 20 Rumah Tangga, 25 Keluarga, 30 Keuangan, 40 Aset, 50 Komunikasi, 60 Kalender, 70 Aktivitas, 80 Galeri, 90 Dokumen, 99 Pengaturan.
- **Dasbor**: implementasikan `Shared\Support\DashboardWidget` dan `$this->app->tag([X::class], DashboardWidget::TAG)`; `render()` memeriksa izin sendiri dan mengembalikan HTML dari view Blade.
- **UI**: `<x-layouts.app title="...">`, `<x-layouts.guest>`, komponen `x-ui.{input,select,textarea,button,card,alert,badge,money}`. Bahasa Indonesia. Tailwind + Alpine (tanpa jQuery/React). Format uang di view: `<x-ui.money :amount="..." currency="IDR" />`. Hormati mobile-first dan label form yang aksesibel.
- **Offline/idempotensi**: klien menyertakan header `Idempotency-Key` pada POST yang menulis data keuangan; server harus mengembalikan hasil yang sama (bukan duplikat) bila key diulang.

## Rentang timestamp migrasi (agar urutan FK benar)

**Reference 2026_01_01_0000xx (paling awal; izin di 0005xx)** · Audit 2026_01_01_0001xx · Access 0002xx · Identity 0003xx · Family 0004xx · **Accounting 2026_01_02_*** · Assets 2026_01_03_* · Planning 2026_01_04_* · Media 2026_01_05_* · Communication 2026_01_06_* · Legacy 2026_01_07_* · Location 2026_01_08_* · Reporting 2026_01_09_*. Kunci asing hanya ke modul dengan rentang lebih awal (atau ke tabelnya sendiri); referensi ke modul yang lebih akhir cukup kolom `uuid` tanpa FK. PK = `uuid` (`HasUuids`, UUIDv7), timestamp `timestampTz`, uang `decimal(20,4)`, tambahkan CHECK constraint untuk enum/aturan penting.

## Tes

- Feature test turunkan dari `Tests\FeatureTestCase` (RefreshDatabase, PostgreSQL). Pembantu skenario: `Tests\Support\World::{user, household, member, personId}`.
- Constraint trigger `DEFERRED` tidak aktif di dalam transaksi tes; panggil `DB::statement('SET CONSTRAINTS ALL IMMEDIATE')` setelah menulis untuk memicu pemeriksaannya.
- `auth()->guard` menyimpan user antar request dalam satu tes; gunakan `app('auth')->forgetGuards()` bila menguji transisi login/logout.
- Wajib ada tes untuk: aturan bisnis, otorisasi (akses lintas rumah tangga ditolak, IDOR), dan jalur gagal. Skenario E2E PRD §19.4 dituangkan sebagai tes.

## Git (aturan pemilik repo)

- Branch `jenis/ringkasan-singkat` huruf kecil (`feat/...`, `fix/...`, `docs/...`); jangan bekerja langsung di `master`.
- Conventional Commits (`feat(accounting): ...`), satu tujuan per commit.
- **Pesan commit dan deskripsi PR TANPA atribusi Claude/asisten** (tanpa `Co-Authored-By`, tanpa "Generated with").
- Identitas commit lewat `git -c user.name=bahrimard -c user.email=bahrimardiansyah@gmail.com commit ...` (config git mesin ini kosong; jangan mengubahnya).
- Jangan `git push` kecuali diminta pemilik.
