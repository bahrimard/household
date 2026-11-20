<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Kode pos per kelurahan/desa. Terpisah dari ref_regions karena satu kelurahan/desa dapat (dalam sumber tertentu)
 * punya lebih dari satu kode pos, dan sumbernya berbeda dari sumber kode wilayah. Diisi oleh `reference:import-postal-codes`.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ref_postal_codes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('village_code', 13);
            $table->char('postal_code', 5);
            $table->string('source', 60);
            $table->timestampsTz();

            $table->unique(['village_code', 'postal_code']);
            $table->foreign('village_code')->references('code')->on('ref_regions')->restrictOnDelete();
        });
        DB::statement("ALTER TABLE ref_postal_codes ADD CONSTRAINT ref_postal_codes_village_chk CHECK (village_code ~ '^[0-9]{2}\.[0-9]{2}\.[0-9]{2}\.[0-9]{4}$')");
        DB::statement("ALTER TABLE ref_postal_codes ADD CONSTRAINT ref_postal_codes_format_chk CHECK (postal_code ~ '^[0-9]{5}$')");
    }

    public function down(): void
    {
        Schema::dropIfExists('ref_postal_codes');
    }
};
