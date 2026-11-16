# ADR-0001: Arsitektur modular monolith

## Inti
- **Status**: disetujui pemilik dalam percakapan pada 16 November 2026 (opsi modular monolith dipilih atas SOA dan microservices).
- **Konteks**: Family Household Management Platform (PRD v1.0) punya 10 modul yang saling terkait erat. Contohnya alur pembelian → jurnal → aset → penyusutan (PRD §14.1) harus atomik, dan PRD §15.4 poin 13 mewajibkan transaksi database untuk posting keuangan. Tim terdiri dari satu pengembang, belum ada kebutuhan skala atau tim terpisah per layanan. PRD §15.1 menyarankan modular monolith dan melarang memulai dari microservices tanpa alasan operasional.
- **Keputusan**: satu aplikasi Laravel yang dideploy sebagai satu unit dengan satu database PostgreSQL, dibagi menjadi modul berbatas jelas di `app/Modules/<Nama>`:

  | Modul | Cakupan PRD |
  |---|---|
  | Audit | audit_logs, file_access_logs (append-only) |
  | Access | roles, permissions, evaluasi otorisasi, kebijakan berbagi |
  | Identity | MOD-01: akun, MFA, perangkat, token API, ekspor/hapus data |
  | Family | MOD-02: person, relasi, rumah tangga, undangan, pohon keluarga |
  | Accounting | MOD-03 |
  | Assets | MOD-04 |
  | Planning | MOD-08 |
  | Media | MOD-09 |
  | Communication | MOD-05 |
  | Legacy | MOD-06 |
  | Location | MOD-07 |
  | Reporting | MOD-10: pencarian, laporan, integrasi |

- **Aturan batas** (dijaga tes `tests/Architecture/ModuleBoundaryTest.php`):
  1. Modul lain hanya boleh memakai namespace publik sebuah modul: `Contracts`, `Events`, `Data`. Model Eloquent, service, dan controller bersifat internal.
  2. Komunikasi antar modul lewat interface (Contracts) atau domain event (Events). Tidak ada relasi Eloquent atau query lintas modul pada tabel milik modul lain.
  3. Lapisan `Domain` bebas framework (tanpa `Illuminate\*`). Logika bisnis tidak tinggal di controller.
  4. `app/Shared` (Money, Decimal, ModuleProvider, NavRegistry) tidak boleh bergantung pada modul.
  5. Setiap modul menemukan sendiri migrasi, rute, dan view lewat `ModuleProvider`; `bootstrap/providers.php` memuat modul secara otomatis.
- **Lapisan di tiap modul**: `Domain` (aturan murni) → `Application` (use case, transaksi) → `Infrastructure` (Eloquent, adapter) → `Http` (controller tipis, rute, view).

## Konsekuensi
- **Didapat**: transaksi ACID lintas modul tanpa saga; satu deploy; pengujian sederhana; biaya operasi rendah.
- **Hilang**: skala per modul tidak independen; batas modul hanya dijaga disiplin dan tes arsitektur, bukan jaringan.
- **Risiko diterima**: modul bisa merembes jika tes arsitektur dilonggarkan. FK database lintas modul diperbolehkan demi integritas data.

## Alternatif yang ditolak
- **SOA** dengan service bus: kontrak dan infrastruktur integrasi tidak sebanding dengan satu tim kecil.
- **Microservices**: posting keuangan menjadi transaksi terdistribusi (saga, eventual consistency) pada data yang harus selalu seimbang; beban operasi (observabilitas, deployment, versi kontrak) berlebihan.

## Kapan ditinjau ulang
- Modul Media atau Location memerlukan skala atau siklus rilis berbeda (kandidat pertama untuk dipisah, karena paling sedikit transaksi bersama dengan Accounting).
- Tim bertambah sehingga kepemilikan per modul perlu deployment terpisah.
