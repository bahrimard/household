# Data kode pos (Pos Indonesia)

Sumber data kode pos per kelurahan/desa untuk tabel `ref_postal_codes`. Pilihan pemilik: rujukan Pos Indonesia, karena Pos Indonesia yang menerbitkan kode pos; Dukcapil/Kemendagri hanya menerbitkan kode wilayah.

## Berkas

- `database/data/kodepos/kodepos-posindonesia-2026-11-23.csv`: format `kode,kodepos` (kode wilayah Kemendagri, 5 digit kode pos), 82.835 baris.
- `database/data/kodepos/tidak-cocok-2026-11-23.txt`: 927 kode kelurahan/desa yang tidak berhasil dicocokkan; kode posnya dikosongkan (isi manual di form), bukan ditebak.
- `scripts/kodepos/match_pos.py`: skrip pencocokan nama (lihat bawah).

## Impor

```
php artisan reference:import-postal-codes --file=database/data/kodepos/kodepos-posindonesia-2026-11-23.csv --source="posindonesia 2026-11-23 (cocok nama)"
```

Di Docker, jalankan sebagai `www-data` (`docker compose exec -u www-data app php artisan ...`). Perintah ini idempoten: pasangan yang tidak ada di berkas dihapus.

## Cara data diperoleh (2026-11-23)

1. Situs pencarian resmi `https://kodepos.posindonesia.co.id/` (formulir publik, POST `kodepos=<istilah>` ke `/CariKodepos`). Tidak ada unduhan massal atau API resmi yang ditemukan.
2. Istilah `KAB.` dan `KOTA` masing-masing satu permintaan, hasilnya diurai dari tabel HTML. Hasil: 85.297 baris unik (nama kelurahan, kecamatan, kabupaten/kota, provinsi, kode pos) untuk 513 kabupaten/kota di 38 provinsi. Tidak ada kelurahan yang punya lebih dari satu kode pos di sumber ini.
3. Pos Indonesia memuat nama, bukan kode wilayah Kemendagri. Nama dicocokkan ke `ref_regions` oleh `scripts/kodepos/match_pos.py` secara berjenjang: (1) cocok persis provinsi, kabupaten/kota, kecamatan, kelurahan setelah normalisasi (huruf besar, tanpa tanda baca, "KAB."/"KOTA ADM." dibakukan); (2) tanpa kecamatan; (3) tanpa kabupaten; (4) cocok ejaan berdekatan, konservatif dan harus unik. Pasangan yang ambigu tidak dipakai.

## Hasil pencocokan

| Tahap | Jumlah |
|---|---|
| Persis | 79.084 |
| Tanpa kecamatan | 1.665 |
| Tanpa kabupaten | 365 |
| Ejaan berdekatan (fuzzy) | 1.721 |
| **Total dicocokkan** | **82.835 dari 83.762** (98,9%) |
| Tidak dicocokkan (dikosongkan) | 927 |

Baris sumber yang tidak terpakai: 2.462 (Pos Indonesia memuat lebih banyak satuan daripada daftar Kemendagri 2025).

## Perbandingan dengan `cahyadsn/wilayah_kodepos` (MIT)

Dataset itu sempat diimpor lebih dulu. Dibandingkan dengan Pos Indonesia, kode posnya sama hanya pada 53,9% kelurahan. Pengecekan manual 10 kelurahan acak ke situs Pos Indonesia: 6 cocok, 4 berbeda; setelah data Pos dipakai, semuanya cocok. Karena itu dataset cahyadsn tidak dipakai.

## Batas dan catatan

- Sumber ini hasil pembacaan pencarian publik, bukan berkas resmi yang diterbitkan Pos Indonesia; kelengkapan dan ketepatannya mengikuti situs itu. Ketentuan penggunaan situs belum ditelaah.
- 1.721 baris berasal dari pencocokan ejaan berdekatan, dan belum diverifikasi satu per satu.
- Kode kelurahan mengikuti `ref_regions` (Kepmendagri). Bila daftar wilayah diperbarui, jalankan ulang pencocokan.
- Skrip membaca `ref.txt` (kode|kelurahan|kecamatan|kabupaten|provinsi dari `ref_regions`, level 4), `pos.json` (hasil pembacaan Pos) dan, opsional untuk perbandingan, `../kodepos-out/kodepos.csv`.
