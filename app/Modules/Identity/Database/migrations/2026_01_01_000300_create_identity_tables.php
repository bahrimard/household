<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestampTz('email_verified_at')->nullable();
            $table->string('password')->nullable();            // null = akun hanya-OAuth
            $table->string('status', 20)->default('active');    // active | suspended | pending_deletion | deleted
            $table->string('locale', 10)->default('id');
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->string('phone', 32)->nullable();
            $table->timestampTz('phone_verified_at')->nullable();
            $table->uuid('managed_by_user_id')->nullable();   // alur wali untuk anak (FK ditambahkan setelah tabel dibuat)
            $table->text('two_factor_secret')->nullable();       // terenkripsi
            $table->text('two_factor_recovery_codes')->nullable(); // terenkripsi
            $table->timestampTz('two_factor_confirmed_at')->nullable();
            $table->timestampTz('deletion_requested_at')->nullable();
            $table->timestampTz('deletion_scheduled_at')->nullable();
            $table->timestampTz('last_login_at')->nullable();
            $table->rememberToken();
            $table->timestampsTz();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->foreign('managed_by_user_id')->references('id')->on('users')->nullOnDelete();
        });
        DB::statement("ALTER TABLE users ADD CONSTRAINT users_status_chk CHECK (status IN ('active','suspended','pending_deletion','deleted'))");
        DB::statement('CREATE UNIQUE INDEX users_email_lower_unique ON users (lower(email))');

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestampTz('created_at')->nullable();
        });

        Schema::create('user_profiles', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->string('display_name')->nullable();
            $table->string('avatar_path')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('gender', 20)->nullable();
            // Pengaturan privasi: field profil mana yang boleh dilihat anggota rumah tangga (default: tidak ada).
            $table->jsonb('privacy')->nullable();
            $table->timestampsTz();
        });

        Schema::create('devices', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('name');
            $table->string('platform', 50)->nullable();
            $table->string('push_token')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->timestampTz('last_seen_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('oauth_identities', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('provider', 30);
            $table->string('provider_user_id');
            $table->timestampsTz();

            $table->unique(['provider', 'provider_user_id']);
        });

        // Token API (Laravel Sanctum) dengan pemilik ber-UUID.
        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->id();
            $table->uuidMorphs('tokenable');
            $table->text('name');
            $table->string('token', 64)->unique();
            $table->text('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('personal_access_tokens');
        Schema::dropIfExists('oauth_identities');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('user_profiles');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
