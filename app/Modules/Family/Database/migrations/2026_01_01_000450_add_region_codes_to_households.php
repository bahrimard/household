<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alamat terstruktur rumah tangga memakai kode wilayah Kemendagri (modul Reference, rentang migrasi lebih awal sehingga FK sah).
 * Kolom teks lama `regional` dan `state` DIPERTAHANKAN (data lama tidak diubah, dan tetap dipakai untuk alamat di luar Indonesia).
 * Pengisian kode dari teks lama dilakukan perintah `family:backfill-household-regions` (idempotent, ada --dry-run).
 * Migrasi ini dapat dibalik: down() hanya membuang kolom baru.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('households', function (Blueprint $table) {
            $table->string('province_code', 13)->nullable()->after('state');
            $table->string('regency_code', 13)->nullable()->after('province_code');
            $table->string('district_code', 13)->nullable()->after('regency_code');
            $table->string('village_code', 13)->nullable()->after('district_code');

            $table->foreign('province_code')->references('code')->on('ref_regions')->restrictOnDelete();
            $table->foreign('regency_code')->references('code')->on('ref_regions')->restrictOnDelete();
            $table->foreign('district_code')->references('code')->on('ref_regions')->restrictOnDelete();
            $table->foreign('village_code')->references('code')->on('ref_regions')->restrictOnDelete();
            $table->index('province_code');
            $table->index('regency_code');
        });

        // Rantai harus utuh dan berurutan: tiap kode turunan kode di atasnya dan panjangnya sesuai tingkat.
        DB::statement(<<<'SQL'
            ALTER TABLE households ADD CONSTRAINT households_region_chain_chk CHECK (
                (province_code IS NULL OR char_length(province_code) = 2)
                AND (regency_code IS NULL OR (province_code IS NOT NULL AND char_length(regency_code) = 5 AND regency_code LIKE province_code || '.%'))
                AND (district_code IS NULL OR (regency_code IS NOT NULL AND char_length(district_code) = 8 AND district_code LIKE regency_code || '.%'))
                AND (village_code IS NULL OR (district_code IS NOT NULL AND char_length(village_code) = 13 AND village_code LIKE district_code || '.%'))
            )
            SQL);
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE households DROP CONSTRAINT IF EXISTS households_region_chain_chk');
        Schema::table('households', function (Blueprint $table) {
            $table->dropForeign(['province_code']);
            $table->dropForeign(['regency_code']);
            $table->dropForeign(['district_code']);
            $table->dropForeign(['village_code']);
            $table->dropColumn(['province_code', 'regency_code', 'district_code', 'village_code']);
        });
    }
};
