# DevTools (SEMENTARA, khusus development)

Tombol "DEV · Reset DB" melayang di pojok kiri bawah setiap halaman HTML. Menekannya (setelah konfirmasi) menjalankan
`migrate:fresh`, impor ulang wilayah (`reference:import-regions`), dan `cache:clear`, sehingga database kembali seperti baru:
tidak ada user, rumah tangga, atau data lain. Data acuan (negara, mata uang, wilayah) tetap terisi.

Hanya aktif bila SEMUA terpenuhi: `APP_ENV=local`, `APP_DEBUG=true`, dan host permintaan `localhost`, `127.0.0.1`, `*.localhost`, atau `*.test`.
Di luar itu rute dan middleware tidak terdaftar sama sekali (tes `DevResetGuardTest` menjaganya).

**Cara menghapus setelah testing selesai**: hapus folder `app/Modules/DevTools` dan `tests/Feature/DevTools`.
Tidak ada berkas lain yang mereferensikan modul ini (modul ditemukan otomatis, tombol disuntikkan lewat middleware).
