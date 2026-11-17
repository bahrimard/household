# ADR-0004: Master data (data referensi) dan wilayah administrasi Indonesia

## Inti
- **Status**: diusulkan oleh agen pengembang pada 17 November 2026, menunggu persetujuan pemilik (butir keputusan pemilik di bagian akhir).
- **Konteks**: beberapa isian di aplikasi sebenarnya data acuan tetapi berupa teks bebas atau enum yang ditanam di kode: alamat rumah tangga (`regional` dan `state` teks bebas, `country_code` diketik tangan), mata uang dasar (diketik), zona waktu (diketik pada profil dan rumah tangga), bahasa antarmuka (`['id','en']` di controller), dan pilihan jenis kelamin (disalin di tiga tempat). Tanpa sumber tunggal, nilai bisa liar (`"jabar"`, `"Kota Bandung"`, `"bandung"`), tidak dapat divalidasi, dan tidak dapat dipakai modul lain (laporan per wilayah, Location, Reporting).
- **Keputusan**: modul baru `app/Modules/Reference` yang memiliki semua data acuan global, hanya-baca bagi pengguna, dengan kontrak baca `RegionDirectory` dan `ReferenceLookup` (`Contracts/` + `Data/`) untuk modul lain.

## Dasar rujukan dari knowledge pemilik
Folder knowledge (`Claude-Second-Brain/kit/knowledge/03-resources`, 265 catatan) **tidak memuat bahan khusus kode wilayah, ISO 3166/639, atau daftar bank**; pencarian kata kunci (Kemendagri, BPS, kode wilayah, ISO 3166) tidak menemukannya. Yang relevan dan dipakai sebagai pedoman rancangan:
- **Tata kelola data berbasis DAMA-DMBOK**: area "Reference and Master Data", peran owner/steward/custodian, katalog dataset (nama, definisi, sumber, versi), kualitas data. Diwujudkan sebagai tabel katalog `ref_datasets` (sumber, versi, lisensi, status verifikasi, steward) dan halaman `/reference`.
- **Sistem analis: desain database efisien**: tipe sempit, CHECK/FK sebagai penjaga terakhir, status bukan teks bebas, migrasi aman (expand-contract, dapat dibalik), indeks dari query nyata, baca query plan.
- **Payment: desain ledger**: "jumlah desimal tiap mata uang dari tabel ISO 4217 ... jangan menanam angka dua di kode" → `ref_currencies.minor_unit`.
- **Aksesibilitas WCAG 2.2** dan **UX pola form**: label terhubung, `<select>` asli, status diumumkan, galat dekat field, jangan hanya placeholder.
- **Ringkasan kewajiban PDP**: alamat rumah tangga adalah data pribadi; data acuan sendiri publik. Atribut sensitif yang disediakan (agama, golongan darah) dibuat opsional dan belum dipakai form mana pun.
Tidak ada bahan di knowledge yang dikarang atau diklaim ada di luar itu.

## Sumber data, versi, dan status verifikasi
| Dataset | Sumber | Lisensi | Status |
|---|---|---|---|
| Wilayah (91.599 satuan) | Kepmendagri No. 300.2.2-2430 Tahun 2025 (mengubah 300.2.2-2138 Tahun 2025; menggantikan 100.1.1-6117 Tahun 2022, pendahulunya Permendagri 72/2019 dan 58/2021 sebagaimana dicatat README sumber), lewat redistribusi `cahyadsn/wilayah` `db/wilayah.sql` (commit `d68e8d5`, 2026-02-13), diambil 2026-11-17 | MIT (redistribusi) | **sekunder** |
| Negara (249) | `datasets/country-codes` (ISO 3166-1) + nama Indonesia CLDR (`umpirsky/country-list`), dicocokkan dengan IANA `iso3166.tab` | ODC-PDDL-1.0; MIT/Unicode | sekunder |
| Mata uang (178 aktif) | `datasets/currency-codes` (SIX Group, pemelihara ISO 4217) + nama CLDR | ODC-PDDL-1.0; MIT | sekunder |
| Zona waktu (419) | IANA tzdb `zone.tab` (+ `UTC`) | domain publik | sekunder |
| Bahasa (183) | `datasets/language-codes` (ISO 639-1) + nama CLDR | ODC-PDDL-1.0; Unicode | sekunder |
| Jenis kelamin, agama, status perkawinan, golongan darah, pendidikan | kategori dokumen kependudukan dan praktik klinis baku, disusun agen | daftar nilai internal | **belum diverifikasi** |

**Wilayah, alasan memilih sumber ini**: Dalam pencarian sesi ini tidak ditemukan dataset bermesin berlisensi terbuka yang diterbitkan langsung oleh Kemendagri (keputusan terbit sebagai dokumen berlampiran). `cahyadsn/wilayah` aktif dirawat (dorongan terakhir November 2026), berlisensi MIT, dan memakai kode hierarkis resmi. Alternatif `yonatanyl/KODE-WILAYAH-KEPMENDAGRI-2025` (CC BY 4.0, xlsx, hanya versi 2138, tidak diperbarui sejak Juni 2025) ditolak karena lebih usang.

**Pemeriksaan kewajaran yang dilakukan (bukan sekadar percaya)**: dari berkas sumber dihitung 38 provinsi, 416 kabupaten, 98 kota, 7.285 kecamatan, 8.496 kelurahan, 75.266 desa; sama persis dengan rekap yang diumumkan repositori dan rekap per provinsi (Aceh, Sumatera Utara, Maluku, Papua, Papua Barat Daya, DKI diperiksa satu per satu). Tidak ada kode ganda, tidak ada kode tanpa induk, semua kode berformat 2/5/8/13 karakter. Konvensi kode yang kami pakai untuk membedakan jenis (segmen kedua ≥ 71 = kota; segmen keempat berawalan 1 = kelurahan) menghasilkan jumlah yang sama dengan rekap resmi, sehingga konvensi itu terbukti. Tes `BundledDatasetTest` menjaga angka ini setiap kali snapshot diganti.

**Keterbatasan yang jujur**: (1) sumber **sekunder**: belum dibandingkan baris demi baris dengan lampiran PDF Kepmendagri; (2) header `wilayah.sql` masih menulis "2138" padahal isinya cocok dengan rekap 2430 (kolom bertanda `*` pada README sumber, mis. Aceh, Sumatera Utara, Maluku, Papua, sudah mengikuti 2430); (3) kode pos **tidak** termasuk (kode pos milik PT Pos Indonesia, bukan Kemendagri); tetap isian teks opsional; (4) data wilayah berubah (pemekaran, perubahan nama): snapshot baru diimpor ulang, satuan yang hilang **dinonaktifkan, tidak dihapus**, sehingga alamat lama tetap valid.

## Rancangan
- **Tabel** (semua `uuid` PK UUIDv7, `timestampTz`, CHECK): `ref_regions`, `ref_countries`, `ref_currencies`, `ref_timezones`, `ref_languages`, `ref_values` (daftar nilai kecil per `set_key`), `ref_datasets` (katalog).
- **Wilayah satu tabel hierarkis**, bukan empat tabel: kode Kemendagri sudah hierarkis sehingga induk = kode tanpa segmen terakhir. Integritas dijaga database: CHECK format kode, `level` = jumlah segmen, `parent_code` = kode tanpa segmen terakhir (FK ke `ref_regions.code`, `RESTRICT`), `kind` cocok dengan `level` dan dengan konvensi kode, `is_active` konsisten dengan `deactivated_at`. Indeks: `(parent_code, name)` untuk dropdown, `varchar_pattern_ops` pada kode untuk subpohon, `lower(name)` dan trigram (`pg_trgm`, dipasang bila diizinkan) untuk pencarian.
- **Rentang migrasi baru**: `2026_01_01_0000xx` (paling awal) untuk tabel `ref_*` (`000050`) dan pemuatan data kecil (`000060`), sehingga modul lain (Family `000450`) boleh FK ke `ref_regions`. Izin `reference.view` didaftarkan di `000500` karena tabel peran/izin baru ada setelah Access.
- **Pemuatan**: daftar kecil dimuat oleh migrasi dan `php artisan reference:sync` (upsert menurut kunci alami, baris yang hilang dinonaktifkan, id stabil). Wilayah (91 ribu baris, ~8 detik) lewat `php artisan reference:import-regions [--file=] [--force] [--if-changed]`: validasi seluruh snapshot sebelum menyentuh database, upsert per 1.000 baris dalam satu transaksi, tolak snapshot yang menyusut >10% tanpa `--force`, simpan sha256 berkas agar deploy tidak mengimpor ulang yang sama. `deploy/scripts/deploy.sh` menjalankan impor `--if-changed` dan pengisian alamat lama setelah migrasi. Berkas data ikut modul (`Resources/data`, `regions.csv.gz` 636 KB) agar build reproduksibel dan offline; generator `scripts/reference/build_data.py` (dijalankan pengembang, bukan saat runtime) memvalidasi dan mencatat sha256 sumber di `source-hashes.json`.
- **Kontrak publik** (`Contracts/` + `Data/`): `RegionDirectory` (provinces, children, find, path, search, findByName, isValidSelection) dan `ReferenceLookup` (countries, currencies, timezones, languages, values, valueOptions, datasets). Hasil di-cache dengan nomor versi (`ReferenceCache`): impor menaikkan versi sehingga semua kunci lama gugur serentak, tanpa tag cache.
- **Otorisasi**: web dan API memanggil `Authorizer` dengan izin `reference.view` (tingkat akun, tanpa konteks rumah tangga karena dropdown dipakai juga saat membuat rumah tangga; akun tak aktif, tamu, dan e-mail belum diverifikasi ditolak). Izin diberikan ke kelima peran bawaan. **Tidak ada izin tulis**: dataset resmi hanya berubah lewat perintah operasi, bukan UI. Karena data global dan publik tidak ada risiko IDOR lintas rumah tangga pada modul ini; IDOR tetap diuji pada alamat rumah tangga (Family).
- **UI**: empat `<select>` asli (provinsi → kabupaten/kota → kecamatan → kelurahan/desa) dengan label, tingkat bawah nonaktif sampai induk dipilih (dengan teks penjelas), pencarian wilayah (daftar tombol biasa, bukan combobox kustom), `aria-live` untuk jumlah pilihan, `role="alert"` untuk galat, `aria-busy` saat memuat. Alpine `regionPicker` (`resources/js/region-picker.js`) memanggil `/reference/regions?parent=` atau `?q=`.
- **Penerapan ke form**: rumah tangga (buat dan ubah): negara dari ISO 3166, mata uang dasar dari ISO 4217 (hanya `kind=currency`), zona waktu dari IANA (kelompok Indonesia dengan WIB/WITA/WIT), wilayah bertingkat bila negara = Indonesia, teks bebas `state/regional` bila negara lain. Person dan profil: jenis kelamin dari daftar nilai (kunci lama `male|female|other|undisclosed` dipertahankan), bahasa dari ISO 639-1 yang `is_supported`, zona waktu profil dari IANA.
- **Data lama aman dan dapat dibalik**: kolom teks `regional` dan `state` tidak diubah atau dihapus; kolom baru (`province_code`, `regency_code`, `district_code`, `village_code`, FK ke `ref_regions.code` dengan CHECK rantai) nullable; migrasi punya `down()`. `php artisan family:backfill-household-regions [--dry-run]` mengisi kode dari teks lama **hanya bila cocok persis dan tunggal** (ambigu seperti "Bandung" antara Kota dan Kabupaten dilewati dan dilaporkan), mencatat audit per perubahan, dan idempotent. Nilai tersimpan yang tidak ada di daftar acuan (mis. zona waktu alias lama) tetap diterima saat form disimpan tanpa diubah.

## Yang sengaja tidak dibuat
- **Bank dan penyedia e-wallet**: tidak ada daftar resmi berlisensi terbuka yang dapat diambil andal (kode bank BI/SNAP tidak ada di knowledge dan tidak ditemukan dataset bersumber jelas), dan PRD hanya memodelkan akun bank sebagai akun akuntansi bernama bebas (PRD, bagian akun keuangan), tanpa isian institusi. Menunggu keputusan pemilik.
- **Pekerjaan** (daftar e-KTP ±90 butir) dan **satuan ukur**: tidak ada isian di kode atau PRD yang memakainya; daftar pekerjaan tidak dapat diverifikasi dari sumber resmi di sesi ini.
- **Kategori aset/transaksi, jenis dokumen, jenis acara, jenis relasi keluarga**: tetap di modul pemiliknya. Itu enum domain berstatus CHECK atau data per rumah tangga yang dapat diubah pengguna (`asset_categories`, `relationship_types`, COA), bukan data acuan global; memindahkannya melanggar kepemilikan modul tanpa manfaat.
- Offset UTC zona waktu tidak disimpan (berubah menurut aturan DST); dihitung runtime.

## Konsekuensi
- **Didapat**: alamat terstruktur yang tervalidasi, satu sumber negara/mata uang/zona waktu/bahasa, jejak sumber dan versi tiap dataset, batas modul utuh (`ModuleBoundaryTest` tidak dilonggarkan).
- **Biaya**: ~640 KB berkas data di repo; impor wilayah ~8 detik per snapshot baru; ketergantungan pada redistributor pihak ketiga sampai ada pembanding resmi.
- **Risiko diterima**: sumber sekunder tanpa pembanding baris-per-baris ke PDF; daftar nilai kependudukan belum diverifikasi.

## Keputusan yang butuh pemilik
1. Setujui `cahyadsn/wilayah` (MIT, sekunder) sebagai sumber, atau minta verifikasi acak terhadap lampiran PDF Kepmendagri 300.2.2-2430/2025.
2. Tunjuk **steward** tiap dataset (kolom `ref_datasets.steward` masih kosong) dan jadwal tinjau (usul: tiap semester atau saat Kemendagri menerbitkan Kepmendagri baru).
3. Apakah perlu daftar bank/e-wallet dan pekerjaan? Bila ya, sebutkan sumber resmi atau berkas yang dipercaya.
4. Apakah agama, golongan darah, status perkawinan, dan pendidikan akan dipakai di data person? Bila ya, tentukan klasifikasi data (Private/HighlySensitive) dan landasan pemrosesan UU PDP sebelum form dibuat.
5. Kode pos: pakai teks bebas (sekarang) atau cari dataset berlisensi (Pos Indonesia).

## Kapan ditinjau ulang
- Kemendagri menerbitkan keputusan baru (ganti snapshot, jalankan `build_data.py`, impor ulang).
- Modul lain butuh wilayah bergeometri (batas, koordinat): tambahkan dataset terpisah, bukan melebarkan `ref_regions`.
