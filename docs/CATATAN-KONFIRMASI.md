# Catatan untuk dikonfirmasi pemilik

Dibuat 17 November 2026 setelah seluruh Fase 0 sampai 5 dikerjakan. Ini daftar hal yang perlu keputusan atau pengecekan manusia, bukan daftar pekerjaan yang belum dikerjakan.

## 1. Status ringkas

- 12 modul selesai: Audit, Access, Identity, Family, Accounting, Assets, Planning, Media, Communication, Legacy, Location, Reporting. Ketiga ADR di `docs/adr/`.
- **950 tes lulus** (7.305 assertion), Pint bersih, PHPStan level 5 tanpa error. Termasuk tes arsitektur yang menjaga batas modul, smoke test semua halaman GET untuk lima peran, dan skenario E2E A sampai E dari PRD §19.4.
- Aplikasi sudah dijalankan di Docker (Nginx + PHP-FPM + PostgreSQL + Redis) dan 24 halaman utama dibuka di browser tanpa error. Dasbor tampil benar. Selebihnya UI **belum dinilai secara visual** (hanya dirender dan diperiksa teksnya).
- Tidak ada yang di-push, tidak ada PR. `master` tidak disentuh.

## 2. Branch dan commit (21 commit, belum di-push)

Branch ditumpuk berurutan; masing-masing berisi commit Conventional Commits tanpa atribusi, memakai identitas `bahrimard` lewat `git -c` (config git mesin tidak diubah).

```
master
 └ feat/phase-0-foundation        fondasi: Docker, CI, Identity, Access, Audit, Family, shared kernel, ADR
    └ feat/phase-1-accounting     akuntansi double-entry + kontrak lintas modul
       └ feat/phase-3-planning-media
          └ feat/phase-4-communication-legacy
             └ feat/phase-5-location-reporting
                └ feat/phase-2-assets          (dibuat belakangan karena bergantung pada Accounting)
                   └ fix/integration-e2e-findings   skenario E2E + 6 perbaikan bug
```

**Keputusan:** satu PR besar dari ujung rantai, PR bertingkat per fase, atau merge berurutan? Urutan `phase-2` setelah `phase-5` hanya soal kapan dikerjakan; isinya tidak mengubah fase lain.

Repo kerja: `portfolio\household` kini linked worktree dari repo di `_repos`. `.git` lama (identik dengan `origin/master`) dicadangkan di folder scratchpad sesi; hapus bila tidak perlu. Salinan di `_repos` tetap di `master`.

## 3. Keputusan yang saya ambil tanpa bertanya (mohon dicek)

- UI memakai Blade + Alpine, bukan React TS (sesuai arahan Anda). PostgreSQL 17.
- Jurnal tidak pernah berubah; void membuat jurnal pembalik. Void **ditolak** untuk transaksi yang terkait aset (perolehan, penyusutan, pelepasan, pembelian yang sudah didaftarkan sebagai aset) agar buku besar dan registri aset tidak menyimpang.
- Posting dari status "menunggu persetujuan" butuh persetujuan, kecuali yang memposting punya `finance.approve`.
- Satu mata uang dasar per rumah tangga (konversi multi-mata-uang belum ada).
- Penyusutan: bulan kalender penuh, tanpa pro-rata di bulan pelepasan; saldo menurun memakai faktor 1,5 lalu beralih ke garis lurus. **Persen residu dan laju peluruhan nilai pasar per kategori aset adalah angka tebakan** (`salvage_percent`, `market_decay_percent`); ganti dengan angka yang Anda yakini.
- Chat anak: kebijakan wali default `restricted` (hanya percakapan yang melibatkan wali).
- Retensi riwayat lokasi default 30 hari per pengguna (1 sampai 365).
- Kunci enkripsi berkas dan catatan = `APP_KEY` (sisi server, bukan end-to-end). Kehilangan kunci berarti data terenkripsi tidak terbaca.
- Penghapusan akun = anonimisasi setelah 30 hari tenggang; jurnal dan data keuangan bersama tetap utuh.

## 4. Hal yang butuh keputusan produk/kebijakan (perilaku sengaja belum diubah)

1. **Pemilik tunggal menghapus akun**: rumah tangga bisa tinggal tanpa pemilik aktif. Usul: tolak permintaan hapus akun selama masih pemilik satu-satunya di rumah tangga yang punya anggota lain.
2. **Wasiat hanya untuk peran `owner`**; pasangan berperan admin/member tidak bisa membuat wasiat pribadi. Apakah wasiat pribadi boleh untuk semua dewasa?
3. **Pohon keluarga**: anggota rumah tangga yang sama dapat melihat **nama** (bukan detail) mantan pasangan dan anak-anak dari relasi orang lain. PRD §14.3 meminta tidak ada eksposur otomatis; perlu aturan yang lebih ketat?
4. **Teks bebas yang bertahan setelah anonimisasi**: judul/deskripsi acara dan aktivitas, catatan lawan transaksi, catatan transaksi terposting, `journal_entries.reference`, serta IP/user-agent di `audit_logs` (append-only). Perlu dicek terhadap kebijakan UU PDP.
5. Berbagi eksplisit (catatan/dokumen/media) ke anggota yang dikeluarkan tidak dicabut otomatis (dokumen berbatas waktu; media tidak).
6. Kunci `Idempotency-Key` yang sama dengan payload berbeda mengembalikan transaksi lama tanpa peringatan.
7. Kontak darurat tanpa rumah tangga harus membuat rumah tangga dulu sebelum bisa membuka `/legacy`.

## 5. Belum bisa diverifikasi atau belum dibuat

- **Integrasi eksternal nyata**: Google Calendar, YouTube (unggah, siaran langsung), login Google, ClamAV, dan S3/MinIO nyata hanya diuji dengan `Http::fake()` atau adapter palsu. Perlu kredensial dan uji manual.
- **Lokasi latar belakang** tidak mungkin dari PWA (tracking berjalan saat tab terbuka). Aplikasi native baru dipertimbangkan bila itu kebutuhan inti.
- JavaScript antrean offline (draf transaksi, unggahan media) hanya diuji dari sisi server, belum di browser/ponsel.
- Belum ada: drag-and-drop pemindahan akun COA, ICS import/export, thumbnail video, reaksi/pencarian pesan chat, pembalikan pelepasan aset lewat UI, unit-produksi dan penyesuaian manual penyusutan, UI laporan kustom.
- Belum dikerjakan: uji beban (target p95 < 500 ms PRD §17.1), monitoring eksternal, CSP (ada skrip inline kecil), tinjauan hukum UU PDP dan wasiat. Folder `deploy/` (Caddy HTTPS, Compose produksi, backup/restore terenkripsi) sudah ada dan dicoba di mesin lokal, **belum di server nyata dengan domain publik**.
- Pencarian teks memakai `ILIKE` tanpa indeks khusus; perlu indeks trigram bila data besar.

## 6. Hal yang saya lakukan di luar yang diminta secara eksplisit

- Mengubah `portfolio\household` menjadi worktree (lihat bagian 2) sesuai arahan "pakai repo di `_repos`".
- Scaffold Laravel membawa `CLAUDE.md` dan `AGENTS.md` berisi instruksi pasang Boost dan skrip `curl | iex`; saya **tidak menjalankannya** dan menggantinya dengan `CLAUDE.md` proyek ini.
- Menyalakan Rancher Desktop ketika Docker mati, dan memakai `DOCKER_CONTEXT=default` per perintah (konteks Docker Anda tidak diubah).
- Menyalin PRD ke `docs/prd/` (diabaikan git, tidak ikut commit) agar agen bisa membacanya.
- Membuat akun demo di database dev lokal: `demo@example.test` (rumah tangga "Keluarga Demo"). Atur ulang kata sandinya lewat "Lupa kata sandi" (email masuk ke Mailpit, http://localhost:8025) atau hapus saat tidak perlu.
- Memakai beberapa agen paralel untuk membangun modul; sebagian sempat terhenti oleh batas pemakaian dan dilanjutkan.
- Aturan git Anda (tanpa atribusi Claude) saya utamakan atas atribusi bawaan alat.

## 7. Cara melihat hasilnya

```bash
docker compose up -d --build
docker compose exec app php artisan migrate
docker compose run --rm node sh -c "npm install && npm run build"
# http://localhost:8080  (Mailpit http://localhost:8025)
scripts/test.sh main     # semua tes pada database terpisah
```
Di mesin ini Docker harus aktif (Rancher Desktop). Panduan pengembangan: `CLAUDE.md`; keputusan arsitektur: `docs/adr/`.
