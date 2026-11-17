<?php

use App\Modules\Reference\Application\ReferenceDataLoader;
use Illuminate\Database\Migrations\Migration;

/**
 * Memuat daftar acuan kecil (negara, mata uang, zona waktu, bahasa, daftar nilai) dan katalog dataset.
 * Pembaruan data berikutnya lewat `php artisan reference:sync` (idempotent), bukan dengan mengubah migrasi ini.
 * Wilayah (91 ribu baris) tidak dimuat di sini: `php artisan reference:import-regions`.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(ReferenceDataLoader::class)->loadAll();
    }

    public function down(): void
    {
        // Data dihapus bersama tabelnya oleh migrasi create_reference_tables.
    }
};
