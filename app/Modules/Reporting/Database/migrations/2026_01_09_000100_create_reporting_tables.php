<?php

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Koneksi integrasi pihak ketiga per pengguna. Token TERENKRIPSI (cast `encrypted` di model).
        Schema::create('integration_connections', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 30);                 // google
            $table->text('access_token')->nullable();       // terenkripsi; null setelah dicabut
            $table->text('refresh_token')->nullable();      // terenkripsi
            $table->jsonb('scopes')->default('[]');
            $table->timestampTz('expires_at')->nullable();  // kedaluwarsa access token
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'provider']);
        });
        DB::statement("ALTER TABLE integration_connections ADD CONSTRAINT integration_connections_provider_chk CHECK (provider IN ('google'))");
        DB::statement('CREATE UNIQUE INDEX integration_connections_active_unique ON integration_connections (user_id, provider) WHERE revoked_at IS NULL');

        // Laporan tersimpan/kustom: referensi ke laporan modul lain (report key) + parameter.
        Schema::create('report_definitions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('report_key', 100);
            $table->jsonb('parameters')->default('{}');
            $table->string('visibility', 10)->default('personal');   // personal | household
            $table->timestampsTz();

            $table->index(['household_id', 'user_id']);
        });
        DB::statement("ALTER TABLE report_definitions ADD CONSTRAINT report_definitions_visibility_chk CHECK (visibility IN ('personal','household'))");

        PermissionSeeder::grant('reports.view', 'Membuka pusat Laporan dan laporan tersimpan', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('integrations.manage', 'Menghubungkan/memutus integrasi milik sendiri', ['owner', 'admin', 'member', 'child']);
    }

    public function down(): void
    {
        Schema::dropIfExists('report_definitions');
        Schema::dropIfExists('integration_connections');
    }
};
