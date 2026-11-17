# Deploy produksi

Satu host Linux dengan Docker Compose. Komponen: **Caddy** (HTTPS otomatis, satu-satunya yang terbuka ke luar), **php-fpm** (aplikasi), **worker** antrean, **scheduler**, **PostgreSQL 17**, **Redis 7**. Penyimpanan media disarankan S3 atau yang kompatibel.

Dicoba di mesin pengembangan: build kedua image, migrasi, stack naik sehat (`/health` melaporkan database, Redis, dan antrean OK), HTTPS dan header keamanan aktif, `/.env` dan `/artisan` dijawab 404, serta backup terenkripsi dan restore berhasil. **Belum dicoba di server nyata dengan domain publik**, jadi penerbitan sertifikat Let's Encrypt, pengiriman email, dan S3 belum teruji.

## Prasyarat

- Host Linux dengan Docker Engine + plugin Compose, RAM minimal 2 GB, port 80 dan 443 terbuka.
- DNS A/AAAA domain sudah mengarah ke host (syarat HTTPS otomatis).
- Server SMTP untuk email (verifikasi, reset kata sandi, undangan). Aplikasi **tidak berfungsi penuh tanpa email**.
- Disarankan: bucket S3 privat untuk media, dan tempat penyimpanan cadangan di luar host.

## Pertama kali

```bash
git clone git@github.com:bahrimard/household.git /opt/household && cd /opt/household
cp deploy/env.example deploy/.env
$EDITOR deploy/.env                      # isi semua nilai (lihat tabel di bawah)

# bangkitkan APP_KEY lalu tempel ke deploy/.env
docker compose -f deploy/compose.yaml --env-file deploy/.env run --rm --no-deps app php artisan key:generate --show

deploy/scripts/deploy.sh --no-pull
```

`deploy.sh` mencadangkan database (bila sudah berjalan), membangun image, menjalankan migrasi satu kali, menaikkan layanan, lalu menunggu `/health` sehat.

## Nilai wajib di `deploy/.env`

| Variabel | Catatan |
|---|---|
| `APP_DOMAIN`, `APP_URL` | domain publik; `APP_URL` memakai `https://` |
| `APP_KEY` | **cadangkan terpisah**; hilang = data terenkripsi tidak terbaca |
| `DB_PASSWORD`, `REDIS_PASSWORD` | acak panjang (`openssl rand -base64 32`) |
| `MAIL_*` | SMTP sungguhan |
| `AWS_*`, `MEDIA_DISK=s3` | atau `MEDIA_DISK=local` (di volume `storage`) |
| `BACKUP_PASSPHRASE` | mengenkripsi arsip cadangan |
| `HTTP_PORT`, `HTTPS_PORT` | opsional, bila 80/443 dipakai layanan lain |

`deploy/.env` sudah di-`.gitignore`. Jangan pernah meng-commit-nya.

## Operasi sehari-hari

```bash
deploy/scripts/deploy.sh                 # pembaruan: git pull, build, migrasi, restart
docker compose -f deploy/compose.yaml --env-file deploy/.env ps
docker compose -f deploy/compose.yaml --env-file deploy/.env logs -f --tail=100 app web worker
docker compose -f deploy/compose.yaml --env-file deploy/.env run --rm app php artisan tinker
```

Image diberi tag dari commit (`APP_TAG`), jadi **rollback kode**: `APP_TAG=<tag lama> docker compose up -d`. Bila migrasi baru tidak kompatibel mundur, pulihkan database dari cadangan sebelum migrasi (dibuat otomatis oleh `deploy.sh`).

## Cadangan dan pemulihan

```bash
deploy/scripts/backup.sh                          # database + berkas terenkripsi di storage/app
deploy/scripts/restore.sh deploy/backups/db-<cap-waktu>.dump.enc
deploy/scripts/restore.sh deploy/backups/storage-<cap-waktu>.tar.gz.enc --storage
```

- Jadwalkan lewat cron host (contoh ada di kepala `backup.sh`), dan **salin hasilnya ke luar host**. Cadangan di host yang sama tidak melindungi dari kehilangan host.
- Simpan `APP_KEY` dan `BACKUP_PASSPHRASE` di pengelola rahasia, terpisah dari cadangan.
- Latih `restore.sh` di server uji secara berkala. Cadangan yang belum pernah dipulihkan belum teruji.
- Bila `MEDIA_DISK=s3`, aktifkan versioning/replikasi di sisi penyedia S3; skrip ini tidak mencadangkan bucket.

## Keamanan (daftar periksa sebelum membuka ke publik)

- [ ] `APP_DEBUG=false`, `APP_ENV=production`, `SESSION_SECURE_COOKIE=true` (sudah di contoh).
- [ ] Firewall host hanya membuka 80/443 (dan SSH). PostgreSQL dan Redis tidak punya port publik di Compose ini.
- [ ] Kata sandi acak untuk database dan Redis; `deploy/.env` berizin `600`.
- [ ] SMTP diuji: daftar akun, verifikasi email, reset kata sandi.
- [ ] Bucket S3 privat; kredensial IAM hanya untuk bucket itu.
- [ ] Cadangan terjadwal, terenkripsi, tersalin ke luar host, dan pernah dipulihkan di server uji.
- [ ] Pemantauan `/health` dari luar (UptimeRobot, dll). Respons 503 berarti ada komponen gagal.
- [ ] Pembaruan OS dan image dasar berkala (`docker compose build --pull`).

## Catatan dan batas

- **Satu host.** Tidak ada replikasi database atau failover. Untuk ketersediaan tinggi gunakan PostgreSQL terkelola dan beberapa replika `app`/`worker` di belakang load balancer; sesi dan antrean sudah di Redis, tetapi volume `storage` (dokumen/wasiat terenkripsi) harus pindah ke penyimpanan bersama.
- **Tidak ada pemindai malware** secara default (`MEDIA_SCANNER=none`). Untuk ClamAV jalankan layanan `clamd` sendiri dan isi `MEDIA_SCANNER=clamav`, `CLAMAV_HOST`, `CLAMAV_PORT`.
- **Content-Security-Policy belum dipasang** (ada skrip inline kecil di beberapa view). Header keamanan lain sudah diatur di `caddy/Caddyfile`.
- Uji beban (target p95 < 500 ms di PRD) belum dilakukan; sesuaikan `pm.max_children` di `php/www.conf` dengan RAM.
- Integrasi Google (login, Calendar, YouTube) butuh kredensial OAuth dan redirect URI yang cocok dengan `APP_DOMAIN`.

## Isi folder

```
deploy/
  Dockerfile          image app (php-fpm) dan web (Caddy + aset statis), multi-stage
  compose.yaml        layanan produksi
  env.example         templat konfigurasi (salin ke .env)
  caddy/Caddyfile     HTTPS otomatis, header keamanan, penerusan PHP
  php/                php.ini dan pool php-fpm produksi
  docker/entrypoint.sh  cache konfigurasi saat start, tolak start tanpa APP_KEY
  scripts/            deploy.sh, backup.sh, restore.sh
```
