<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indeks untuk pencarian terbalik kode pos → kelurahan/desa. Indeks unik (village_code, postal_code) hanya
 * melayani pencarian per kelurahan; tanpa indeks ini pencarian per kode pos memindai seluruh tabel (puluhan ribu baris).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ref_postal_codes', function (Blueprint $table) {
            $table->index('postal_code', 'ref_postal_codes_postal_code_idx');
        });
    }

    public function down(): void
    {
        Schema::table('ref_postal_codes', function (Blueprint $table) {
            $table->dropIndex('ref_postal_codes_postal_code_idx');
        });
    }
};
