<?php

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 50)->unique();
            $table->string('name', 100);
            $table->text('description')->nullable();
            $table->boolean('is_system')->default(true);
            $table->timestamps();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 100)->unique();
            $table->string('description', 255)->nullable();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignUuid('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignUuid('permission_id')->constrained('permissions')->cascadeOnDelete();
            $table->primary(['role_id', 'permission_id']);
        });

        // Berbagi eksplisit & sementara; bisa lintas rumah tangga (PRD §4.3, §14.3).
        Schema::create('data_sharing_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('resource_type', 100);
            $table->uuid('resource_id');
            $table->string('grantee_type', 20);   // user | person | household
            $table->uuid('grantee_id');
            $table->string('permission', 10);     // view | edit
            $table->uuid('owner_person_id')->nullable();
            $table->uuid('household_id')->nullable();
            $table->uuid('granted_by_user_id');
            $table->timestampTz('expires_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->uuid('revoked_by_user_id')->nullable();
            $table->timestampsTz();

            $table->index(['resource_type', 'resource_id']);
            $table->index(['grantee_type', 'grantee_id']);
        });
        DB::statement("ALTER TABLE data_sharing_policies ADD CONSTRAINT dsp_grantee_type_chk CHECK (grantee_type IN ('user','person','household'))");
        DB::statement("ALTER TABLE data_sharing_policies ADD CONSTRAINT dsp_permission_chk CHECK (permission IN ('view','edit'))");

        $roles = [
            'owner' => ['Pemilik Rumah Tangga', 'Pembuat/pengelola utama rumah tangga.'],
            'admin' => ['Administrator', 'Mengelola anggota, kategori, agenda, aset, dan konfigurasi.'],
            'member' => ['Anggota', 'Mencatat transaksi sesuai izin, mengikuti agenda, berkomunikasi.'],
            'child' => ['Anak/Tanggungan', 'Akses terbatas: agenda, komunikasi, dokumentasi yang dibagikan.'],
            'external' => ['Keluarga Besar/Eksternal', 'Hanya informasi yang dibagikan secara eksplisit.'],
        ];
        foreach ($roles as $key => [$name, $description]) {
            DB::table('roles')->insert([
                'id' => (string) Str::uuid7(), 'key' => $key, 'name' => $name, 'description' => $description,
                'is_system' => true, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        $adults = ['owner', 'admin', 'member'];
        $managers = ['owner', 'admin'];

        PermissionSeeder::grant('household.view', 'Melihat rumah tangga dan anggotanya', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('household.manage', 'Mengubah pengaturan rumah tangga', $managers);
        PermissionSeeder::grant('household.delete', 'Menghapus/menonaktifkan rumah tangga', ['owner']);
        PermissionSeeder::grant('members.invite', 'Mengundang anggota', $managers);
        PermissionSeeder::grant('members.manage', 'Mengubah peran dan mengeluarkan anggota', $managers);
        PermissionSeeder::grant('family.view', 'Melihat pohon keluarga', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('family.manage', 'Mengelola person dan relasi', $adults);
    }

    public function down(): void
    {
        Schema::dropIfExists('data_sharing_policies');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
