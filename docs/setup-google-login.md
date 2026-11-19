# Setup login Google (lokal dan produksi)

Fitur masuk, daftar, dan bergabung undangan dengan Google (PR #5) **mati sampai kredensial OAuth diisi**. Selama `GOOGLE_CLIENT_ID` atau `GOOGLE_CLIENT_SECRET` kosong, tombol Google tidak tampil dan sistem tetap jalan dengan email + kata sandi.

Checklist cepat:

- [ ] Project dan layar persetujuan (consent screen) dibuat di Google Cloud
- [ ] Test users ditambahkan
- [ ] OAuth client (Web application) dibuat, redirect URI didaftarkan
- [ ] `.env` diisi tiga baris Google
- [ ] Cache konfigurasi dibersihkan
- [ ] Dicoba: login, daftar, dan undangan lewat Google

## 1. Project dan layar persetujuan

1. Buka [Google Cloud Console](https://console.cloud.google.com), buat project baru (mis. "Family Household Dev") atau pilih yang ada.
2. **APIs & Services → OAuth consent screen** (atau **Google Auth Platform**):
   - App name: Family Household
   - User support email dan Developer contact: email pemilik
   - Audience / User type: **External**
3. Tambahkan **Test users**: semua email Google yang dipakai untuk mencoba, termasuk email yang akan diundang saat menguji alur undangan. Selama status aplikasi "Testing", hanya email di daftar ini yang bisa login.
4. Scope cukup bawaan (`openid`, `email`, `profile`). Itu non-sensitif, jadi tidak perlu verifikasi Google.

## 2. OAuth client

1. **APIs & Services → Credentials → Create credentials → OAuth client ID**.
2. Application type: **Web application**.
3. **Authorized redirect URIs** (persis, tanpa garis miring di akhir):

   ```
   http://localhost:8080/auth/google/callback
   ```

4. Authorized JavaScript origins dikosongkan.
5. **Create**, lalu salin **Client ID** dan **Client secret**.

## 3. Isi `.env`

Di file `.env` pada root repo (bukan `.env.example`):

```
GOOGLE_CLIENT_ID=<client id>
GOOGLE_CLIENT_SECRET=<client secret>
GOOGLE_REDIRECT_URI=http://localhost:8080/auth/google/callback
```

Jangan commit `.env` dan jangan membagikan secret lewat chat atau screenshot. File itu sudah diabaikan git.

Bersihkan cache konfigurasi (di mesin ini `docker compose` tidak ada di PATH, jadi pakai binarinya langsung):

```powershell
& "C:\Users\mardi\AppData\Local\Programs\DockerDesktop\resources\cli-plugins\docker-compose.exe" exec app php artisan config:clear
```

## 4. Coba

1. Buka `http://localhost:8080/login`. Tombol **Masuk dengan Google** harus ada.
2. Klik, pilih akun Google yang terdaftar sebagai test user. Anda masuk ke dasbor dan akun dibuat otomatis tanpa formulir.
3. Alur undangan:
   - Login sebagai Pemilik, lalu **Rumah Tangga → Undang** untuk email Google lain.
   - Salin tautan undangan dan buka di jendela incognito.
   - Klik **Gabung dengan Google** dengan akun yang emailnya sama. Anda langsung bergabung.
   - Dengan akun Google yang berbeda harus muncul pesan "berbeda dengan email undangan", tanpa akun baru.

## Catatan

- **Integrasi Kalender ikut berubah.** Kredensial yang sama dipakai **Pengaturan → Kelola integrasi**. Selama kosong, halaman itu memakai adapter simulasi. Setelah diisi, ia mencoba terhubung ke Google sungguhan. Untuk mencobanya: aktifkan **Google Calendar API** di project yang sama, daftarkan redirect URI `http://localhost:8080/settings/integrations/google/callback`, dan isi `GOOGLE_INTEGRATION_REDIRECT` dengan URI itu. Kalau tidak diperlukan, biarkan.
- `redirect_uri_mismatch`: URI di Google Console dan `.env` tidak sama persis (cek `localhost` vs `127.0.0.1`, port `8080`, garis miring akhir).
- "Access blocked" / `access_denied`: email belum masuk daftar test users.
- **Produksi** memakai kunci yang sama di `deploy/env.example`. Daftarkan `https://<domain>/auth/google/callback` sebagai redirect URI tambahan (atau client terpisah). Agar bisa dipakai selain test users, aplikasi perlu dipublikasikan di consent screen.
- Login Google tidak meminta kode 2FA untuk akun yang mengaktifkannya (perilaku lama), dan akun tanpa kata sandi mengonfirmasi aksi sensitif dengan mengetik email. Lihat deskripsi PR #5.
