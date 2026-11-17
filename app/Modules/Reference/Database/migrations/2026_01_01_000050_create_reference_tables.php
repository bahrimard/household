<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Modul Reference: data acuan global (bukan milik rumah tangga). Rentang timestamp 2026_01_01_0000xx
 * sengaja paling awal agar modul lain boleh punya FK ke tabel ref_*. Lihat ADR-0004.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Katalog dataset (DAMA-DMBOK: nama, definisi, pemilik/steward, sumber, versi, status kualitas).
        Schema::create('ref_datasets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 40)->unique();
            $table->string('name', 120);
            $table->text('description');
            $table->string('steward', 120)->nullable();            // peran pemilik data; belum ditunjuk = null
            $table->string('source_name', 200);
            $table->string('source_url', 300);
            $table->string('license', 120);
            $table->string('version', 160);
            $table->string('verification', 12);                    // verified | secondary | unverified
            $table->unsignedInteger('row_count')->default(0);
            $table->string('checksum', 64)->nullable();            // sha256 berkas snapshot yang terakhir dimuat (lewati impor bila sama)
            $table->timestampTz('loaded_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ref_datasets ADD CONSTRAINT ref_datasets_verification_chk CHECK (verification IN ('verified','secondary','unverified'))");

        // Wilayah administrasi (provinsi, kabupaten/kota, kecamatan, kelurahan/desa). Tidak pernah dihapus:
        // satuan yang hilang pada snapshot baru dinonaktifkan agar alamat lama tetap valid.
        Schema::create('ref_regions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('code', 13)->unique();
            $table->string('parent_code', 13)->nullable();
            $table->smallInteger('level');
            $table->string('kind', 10);
            $table->string('name', 100);
            $table->boolean('is_active')->default(true);
            $table->string('source', 60);
            $table->timestampTz('deactivated_at')->nullable();
            $table->timestampsTz();
        });
        Schema::table('ref_regions', function (Blueprint $table) {
            $table->foreign('parent_code')->references('code')->on('ref_regions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_code_format_chk CHECK (code ~ '^[0-9]{2}(\\.[0-9]{2}(\\.[0-9]{2}(\\.[0-9]{4})?)?)?$')");
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_level_chk CHECK (level BETWEEN 1 AND 4 AND level = length(code) - length(replace(code, '.', '')) + 1)");
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_parent_chk CHECK ((level = 1 AND parent_code IS NULL) OR (level > 1 AND parent_code = regexp_replace(code, '\\.[0-9]+$', '')))");
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_kind_chk CHECK ((level = 1 AND kind = 'provinsi') OR (level = 2 AND kind IN ('kabupaten','kota')) OR (level = 3 AND kind = 'kecamatan') OR (level = 4 AND kind IN ('kelurahan','desa')))");
        // Konvensi kode Kemendagri: kota = segmen kedua >= 71; kelurahan = segmen keempat berawalan 1.
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_kind_code_chk CHECK ((level <> 2 OR ((kind = 'kota') = (substring(code from 4 for 2) COLLATE \"C\" >= '71'))) AND (level <> 4 OR ((kind = 'kelurahan') = (substring(code from 10 for 1) = '1'))))");
        DB::statement("ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_name_chk CHECK (btrim(name) <> '')");
        DB::statement('ALTER TABLE ref_regions ADD CONSTRAINT ref_regions_deactivated_chk CHECK (is_active = (deactivated_at IS NULL))');
        DB::statement('CREATE INDEX ref_regions_parent_name_idx ON ref_regions (parent_code, name)');
        DB::statement('CREATE INDEX ref_regions_level_idx ON ref_regions (level)');
        // Pencarian subpohon berdasarkan awalan kode (code LIKE '11.71.%') dan awalan nama.
        DB::statement('CREATE INDEX ref_regions_code_prefix_idx ON ref_regions (code varchar_pattern_ops)');
        DB::statement('CREATE INDEX ref_regions_name_lower_idx ON ref_regions (lower(name) text_pattern_ops)');
        // Pencarian "mengandung" memakai trigram bila ekstensi pg_trgm dapat dipasang (tanpa itu tetap benar, hanya lebih lambat).
        DB::unprepared(<<<'SQL'
            DO $$
            BEGIN
                CREATE EXTENSION IF NOT EXISTS pg_trgm;
                CREATE INDEX IF NOT EXISTS ref_regions_name_trgm_idx ON ref_regions USING gin (lower(name) gin_trgm_ops);
            EXCEPTION WHEN OTHERS THEN
                RAISE NOTICE 'pg_trgm tidak tersedia; indeks trigram dilewati (%).', SQLERRM;
            END
            $$
            SQL);

        Schema::create('ref_countries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('alpha2', 2)->unique();
            $table->char('alpha3', 3)->unique();
            $table->char('numeric', 3)->unique();
            $table->string('name_id', 120);
            $table->string('name_en', 120);
            $table->string('dial_code', 20)->nullable();
            $table->char('currency_code', 3)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ref_countries ADD CONSTRAINT ref_countries_format_chk CHECK (alpha2 ~ '^[A-Z]{2}$' AND alpha3 ~ '^[A-Z]{3}$' AND \"numeric\" ~ '^[0-9]{3}$')");

        Schema::create('ref_currencies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('code', 3)->unique();
            $table->char('numeric', 3)->unique();
            $table->smallInteger('minor_unit')->nullable();
            $table->string('name_id', 120);
            $table->string('name_en', 120);
            $table->string('kind', 10)->default('currency');
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ref_currencies ADD CONSTRAINT ref_currencies_format_chk CHECK (code ~ '^[A-Z]{3}$' AND \"numeric\" ~ '^[0-9]{3}$')");
        DB::statement('ALTER TABLE ref_currencies ADD CONSTRAINT ref_currencies_minor_chk CHECK (minor_unit IS NULL OR minor_unit BETWEEN 0 AND 4)');
        DB::statement("ALTER TABLE ref_currencies ADD CONSTRAINT ref_currencies_kind_chk CHECK (kind IN ('currency','fund','metal','special'))");

        Schema::create('ref_timezones', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('identifier', 64)->unique();
            $table->char('country_alpha2', 2)->nullable();
            $table->string('comment', 200)->nullable();
            $table->string('abbreviation', 8)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->index('country_alpha2');
        });

        Schema::create('ref_languages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->char('alpha2', 2)->unique();
            $table->string('name_id', 120);
            $table->string('name_en', 120);
            $table->boolean('is_supported')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE ref_languages ADD CONSTRAINT ref_languages_format_chk CHECK (alpha2 ~ '^[a-z]{2}$')");

        // Daftar acuan kecil dalam satu tabel: jenis kelamin, agama, status perkawinan, golongan darah, pendidikan.
        Schema::create('ref_values', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('set_key', 40);
            $table->string('code', 40);
            $table->string('label_id', 150);
            $table->string('label_en', 150)->nullable();
            $table->smallInteger('sort_order')->default(0);
            $table->jsonb('attributes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampsTz();
            $table->unique(['set_key', 'code']);
        });
        DB::statement("ALTER TABLE ref_values ADD CONSTRAINT ref_values_format_chk CHECK (set_key ~ '^[a-z_]+$' AND code ~ '^[a-z0-9_+-]+$' AND btrim(label_id) <> '')");
    }

    public function down(): void
    {
        foreach (['ref_values', 'ref_languages', 'ref_timezones', 'ref_currencies', 'ref_countries', 'ref_regions', 'ref_datasets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
