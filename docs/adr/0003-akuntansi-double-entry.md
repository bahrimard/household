# ADR-0003: Model akuntansi double-entry dan aturan posting

## Inti
- **Status**: disetujui bersama ADR-0001 (PRD §6, §15.4).
- **Keputusan**:
  1. **Jurnal tidak pernah berubah.** `journal_entries` dan `journal_lines` hanya INSERT; trigger database menolak UPDATE/DELETE. Koreksi dilakukan dengan jurnal pembalik (compensating entry).
  2. **Seimbang di level database.** Constraint trigger (deferred) menolak commit bila total debit ≠ total kredit sebuah entri; layanan posting juga memeriksa lebih dulu.
  3. **Tidak ada saldo tersimpan.** Saldo dan semua laporan dihitung dari jurnal sehingga selalu dapat direproduksi dan ditelusuri. (Skema lama menyimpan `balance` di tabel akun; itu dihapus.)
  4. **Uang** disimpan sebagai `numeric(20,4)`; di PHP sebagai string desimal (`Money`/`Decimal`, bcmath). Tidak ada float.
  5. **Transaksi sederhana** (income, expense, transfer, dst.) diterjemahkan ke baris jurnal oleh aturan per tipe. Transfer tidak pernah tercatat sebagai pemasukan/pengeluaran; pembelian aset tidak otomatis menjadi beban.
  6. **Draf** boleh diubah; yang sudah **posted** tidak. Posting idempoten (kunci idempotensi) dan memakai transaksi database + kunci baris.
  7. **Periode** dapat dikunci; posting ke periode terkunci ditolak.
  8. **Satu mata uang dasar per rumah tangga.** Konversi multi-mata-uang belum didukung.

## Konsekuensi
- **Didapat**: audit dan rekonsiliasi yang dapat dipercaya; laporan konsisten.
- **Hilang**: koreksi lebih panjang (balik lalu catat ulang); kueri saldo bergantung pada indeks dan agregasi.
- **Risiko diterima**: performa agregasi pada riwayat sangat besar; mitigasi lewat indeks `(account_id, entry_date)` dan, bila perlu, tabel ringkasan periode di masa depan.

## Alternatif yang ditolak
- **Saldo tersimpan + pembaruan**: rawan selisih dan sulit diaudit.
- **Edit jurnal di tempat**: bertentangan dengan PRD §6.3 ("posted transactions must not be silently modified").
