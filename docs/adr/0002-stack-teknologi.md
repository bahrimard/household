# ADR-0002: Stack teknologi

## Inti
- **Status**: disetujui pemilik dalam percakapan pada 16 November 2026, dengan satu perubahan atas usulan awal: antarmuka memakai UI bawaan Laravel (Blade), bukan React TypeScript.
- **Keputusan**:
  - **Backend**: PHP 8.4, Laravel 13, REST API (`/api/v1`, Laravel Sanctum) dan antrean kerja (Redis).
  - **Database**: PostgreSQL 17 (gratis, open source). Alasan: tipe `numeric` presisi tetap untuk uang, UUID, constraint dan trigger untuk menjaga jurnal tidak berubah, indeks parsial.
  - **UI**: Blade + Alpine.js + Tailwind CSS (Vite), responsif mobile-first, bahasa Indonesia. PWA (manifest + service worker) untuk dukungan offline dasar.
  - **Penyimpanan objek**: S3-compatible (MinIO di dev) lewat `Storage` Laravel.
  - **Infrastruktur**: Docker Compose (php-fpm, Nginx, PostgreSQL, Redis, MinIO, Mailpit), GitHub Actions untuk CI.
- **Konteks**: PRD §15.2 menyebut React + TypeScript sebagai usulan, bukan keharusan. Dengan satu pengembang dan satu codebase, Blade menghindari dua toolchain, duplikasi validasi, dan kebutuhan API untuk setiap layar.

## Konsekuensi
- **Didapat**: satu bahasa dan satu deployable, SSR bawaan, formulir dan validasi sisi server tunggal.
- **Hilang**: interaksi sisi klien yang sangat kaya (mis. drag-and-drop pohon akun) lebih berat dibuat; native mobile perlu proyek terpisah yang memakai REST API yang sama.
- **Risiko diterima**: lokasi latar belakang dan push notification asli tidak bisa dari PWA; lihat catatan Fase 5.

## Alternatif yang ditolak
- **React + TypeScript SPA**: dua toolchain dan lapisan API penuh, tidak diperlukan untuk skala ini.
- **MySQL/MariaDB**: dump lama (2019) memakainya, tetapi skemanya ditulis ulang total, jadi tidak ada alasan mempertahankannya.

## Kapan ditinjau ulang
- Dibutuhkan aplikasi native (lokasi latar belakang, push): pertimbangkan klien React Native di atas REST API yang sama.
