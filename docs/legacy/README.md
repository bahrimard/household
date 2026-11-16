# Dump database lama (2019)

`household-2019.sql` adalah dump phpMyAdmin dari prototipe awal (MariaDB 10.4, 9 tabel). Disimpan hanya sebagai referensi sejarah dan **tidak dipakai** oleh aplikasi sekarang.

Alasan skema ini tidak dilanjutkan (lihat juga ADR-0003 dan PRD §15):
- `users.house_id` membatasi satu pengguna ke satu rumah tangga; tidak ada person, relasi, atau keanggotaan.
- Saldo tersimpan di `accounts.balance` dan `master_accounts.balance` (bisa melenceng dari jurnal).
- `journals` tanpa status/pembuat dan tanpa pemeriksaan debit = kredit; presisi `total_debit` (10,2) berbeda dari `amount` (20,3).
- `houses.name` bertipe INT; `state`/`country` tanpa FK; `countries` dan `currencies` tidak terhubung.
- ID auto-increment (PRD meminta UUID), FK melingkar `houses` ↔ `users`, tidak ada tabel izin, tidak ada `audit_logs`.
