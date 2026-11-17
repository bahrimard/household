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
        // Persetujuan: pemilik lokasi (subject) mengizinkan viewer dengan cakupan tertentu (PRD §10.2).
        Schema::create('location_permissions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('subject_user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('viewer_user_id')->constrained('users')->cascadeOnDelete();
            $table->string('scope', 20);                          // live | history | emergency
            $table->string('consent_version', 30);                // versi teks persetujuan yang disetujui
            $table->foreignUuid('granted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('guardian_managed')->default(false);  // diberikan wali atas nama anak
            $table->timestampTz('granted_at');
            $table->timestampTz('expires_at')->nullable();        // null = berlaku sampai dicabut (pilihan eksplisit)
            $table->timestampTz('revoked_at')->nullable();
            $table->foreignUuid('revoked_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('sharing_policy_id')->nullable()->constrained('data_sharing_policies')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['viewer_user_id', 'household_id']);
            $table->index(['subject_user_id', 'household_id']);
        });
        DB::statement("ALTER TABLE location_permissions ADD CONSTRAINT location_permissions_scope_chk CHECK (scope IN ('live','history','emergency'))");
        DB::statement('ALTER TABLE location_permissions ADD CONSTRAINT location_permissions_not_self_chk CHECK (subject_user_id <> viewer_user_id)');
        DB::statement('ALTER TABLE location_permissions ADD CONSTRAINT location_permissions_expiry_chk CHECK (expires_at IS NULL OR expires_at > granted_at)');
        DB::statement('CREATE UNIQUE INDEX location_permissions_active_unique ON location_permissions (household_id, subject_user_id, viewer_user_id, scope) WHERE revoked_at IS NULL');

        // Sesi berbagi: terlihat oleh pemiliknya, dibatasi waktu atau terus-menerus atas pilihan eksplisit.
        Schema::create('location_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('precision_mode', 10)->default('exact');   // exact | approx
            $table->string('status', 10)->default('active');          // active | stopped | expired
            $table->boolean('save_history')->default(false);
            $table->uuid('device_id')->nullable();                    // dari nama token API; tanpa FK (diisi server, bukan klien)
            $table->timestampTz('started_at');
            $table->timestampTz('stopped_at')->nullable();
            $table->timestampTz('expires_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'status']);
        });
        DB::statement("ALTER TABLE location_shares ADD CONSTRAINT location_shares_precision_chk CHECK (precision_mode IN ('exact','approx'))");
        DB::statement("ALTER TABLE location_shares ADD CONSTRAINT location_shares_status_chk CHECK (status IN ('active','stopped','expired'))");
        DB::statement("CREATE UNIQUE INDEX location_shares_one_active ON location_shares (user_id) WHERE status = 'active'");

        // Rekaman titik lokasi. Koordinat TERENKRIPSI (cast `encrypted` di model) karena HighlySensitive (PRD §16.2).
        Schema::create('location_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('share_id')->constrained('location_shares')->cascadeOnDelete();
            $table->uuid('device_id')->nullable();
            $table->text('latitude');
            $table->text('longitude');
            $table->decimal('accuracy_m', 9, 2)->nullable();
            $table->decimal('speed_mps', 9, 2)->nullable();
            $table->unsignedSmallInteger('battery_pct')->nullable();
            $table->timestampTz('recorded_at');
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['user_id', 'recorded_at']);
            $table->index(['household_id', 'user_id', 'recorded_at']);
            $table->index('recorded_at');
        });
        DB::statement('ALTER TABLE location_records ADD CONSTRAINT location_records_battery_chk CHECK (battery_pct IS NULL OR battery_pct <= 100)');

        Schema::create('emergency_incidents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('kind', 12);                              // sos | check_in
            $table->text('latitude')->nullable();                    // terenkripsi
            $table->text('longitude')->nullable();                   // terenkripsi
            $table->text('message')->nullable();                     // terenkripsi
            $table->string('status', 15)->default('open');           // open | acknowledged | resolved
            $table->string('idempotency_key', 80)->nullable();
            $table->unsignedSmallInteger('notified_count')->default(0);
            $table->foreignUuid('acknowledged_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->foreignUuid('resolved_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('resolved_at')->nullable();
            $table->timestampTz('scrubbed_at')->nullable();          // koordinat & pesan dihapus oleh retensi
            $table->timestampsTz();

            $table->index(['household_id', 'status']);
            $table->index(['user_id', 'created_at']);
        });
        DB::statement("ALTER TABLE emergency_incidents ADD CONSTRAINT emergency_incidents_kind_chk CHECK (kind IN ('sos','check_in'))");
        DB::statement("ALTER TABLE emergency_incidents ADD CONSTRAINT emergency_incidents_status_chk CHECK (status IN ('open','acknowledged','resolved'))");
        DB::statement('CREATE UNIQUE INDEX emergency_incidents_idem_unique ON emergency_incidents (user_id, idempotency_key) WHERE idempotency_key IS NOT NULL');

        // Retensi rekaman lokasi per pengguna (PRD §10.3: harus dapat dikonfigurasi).
        Schema::create('location_settings', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('retention_days')->default(30);
            $table->foreignUuid('updated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement('ALTER TABLE location_settings ADD CONSTRAINT location_settings_retention_chk CHECK (retention_days BETWEEN 1 AND 365)');

        PermissionSeeder::grant('location.share', 'Mengatur persetujuan dan berbagi lokasi milik sendiri', ['owner', 'admin', 'member', 'child']);
        // Melihat lokasi orang lain hanya lewat persetujuan eksplisit (bukan peran): tidak diberikan ke peran mana pun.
        PermissionSeeder::grant('location.view', 'Melihat lokasi anggota (hanya lewat persetujuan eksplisit pemilik lokasi)', []);
        PermissionSeeder::grant('location.manage_child', 'Wali mengatur persetujuan lokasi atas nama anak', ['owner', 'admin']);
    }

    public function down(): void
    {
        Schema::dropIfExists('location_settings');
        Schema::dropIfExists('emergency_incidents');
        Schema::dropIfExists('location_records');
        Schema::dropIfExists('location_shares');
        Schema::dropIfExists('location_permissions');
    }
};
