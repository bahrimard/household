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
        // ---- Dokumen penting (versi imutable, berkas terenkripsi di disk) ----
        Schema::create('documents', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->nullable()->constrained('households');
            $table->foreignUuid('owner_person_id')->constrained('persons');
            $table->uuid('created_by_user_id')->nullable();          // tanpa FK: tetap utuh saat akun dianonimkan
            $table->string('title', 200);
            $table->string('category', 20);                           // identity|legal|financial|medical|legacy|other
            $table->string('classification', 20)->default('highly_sensitive');
            $table->uuid('current_version_id')->nullable();           // versi terbaru (document_versions)
            $table->boolean('legacy_shareable')->default(false);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['owner_person_id', 'deleted_at']);
            $table->index(['household_id', 'deleted_at']);
        });
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_category_chk CHECK (category IN ('identity','legal','financial','medical','legacy','other'))");
        DB::statement("ALTER TABLE documents ADD CONSTRAINT documents_classification_chk CHECK (classification IN ('shared','restricted','private','highly_sensitive'))");

        Schema::create('document_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('document_id')->constrained('documents');
            $table->unsignedInteger('version_number');
            $table->string('storage_path', 255);                      // nama acak; berkas terenkripsi (bukan URL publik)
            $table->text('original_name');                            // terenkripsi
            $table->string('mime', 150);                              // hasil finfo, bukan klaim klien
            $table->unsignedBigInteger('size_bytes');                 // ukuran plaintext
            $table->char('sha256', 64);                               // hash plaintext
            $table->unsignedInteger('chunk_count');                   // jumlah potongan terenkripsi (deteksi pemotongan berkas)
            $table->text('change_note')->nullable();                  // terenkripsi
            $table->uuid('uploaded_by_user_id')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['document_id', 'version_number']);
        });

        // ---- Wasiat (versi imutable) ----
        Schema::create('wills', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_person_id')->constrained('persons');
            $table->foreignUuid('household_id')->nullable()->constrained('households');
            $table->uuid('created_by_user_id')->nullable();
            $table->string('title', 200);
            $table->string('status', 20)->default('draft');           // draft|active|revoked
            $table->uuid('current_version_id')->nullable();
            $table->boolean('legacy_shareable')->default(false);
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['owner_person_id', 'deleted_at']);
        });
        DB::statement("ALTER TABLE wills ADD CONSTRAINT wills_status_chk CHECK (status IN ('draft','active','revoked'))");

        Schema::create('will_versions', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('will_id')->constrained('wills');
            $table->unsignedInteger('version_number');
            $table->text('content');                                  // terenkripsi
            $table->text('change_note')->nullable();                  // terenkripsi
            $table->date('document_date')->nullable();
            $table->uuid('document_version_id')->nullable();          // berkas pendukung (document_versions)
            $table->uuid('created_by_user_id')->nullable();
            $table->timestampTz('sealed_at')->useCurrent();           // versi disegel saat dibuat (tak dapat diubah)
            $table->timestampTz('created_at')->useCurrent();

            $table->unique(['will_id', 'version_number']);
        });
        Schema::table('will_versions', function (Blueprint $table) {
            $table->foreign('document_version_id')->references('id')->on('document_versions');
        });

        Schema::create('will_beneficiaries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('will_version_id')->constrained('will_versions');
            $table->foreignUuid('person_id')->nullable()->constrained('persons');
            $table->text('name');                                     // terenkripsi
            $table->decimal('share_percent', 7, 4)->nullable();       // persentase (bukan uang), 0..100
            $table->text('share_description')->nullable();            // terenkripsi
            $table->text('notes')->nullable();                        // terenkripsi
            $table->timestampTz('created_at')->useCurrent();
        });
        DB::statement('ALTER TABLE will_beneficiaries ADD CONSTRAINT will_beneficiaries_share_chk CHECK (share_percent IS NULL OR (share_percent >= 0 AND share_percent <= 100))');

        // ---- Akses darurat ----
        Schema::create('legacy_contacts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_person_id')->constrained('persons');
            $table->foreignUuid('owner_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('contact_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignUuid('contact_person_id')->nullable()->constrained('persons');
            $table->string('role', 20);                               // trustee|executor|emergency
            $table->string('activation_policy', 30)->default('auto_after_wait'); // auto_after_wait|manual_approval
            $table->unsignedSmallInteger('waiting_period_days')->default(7);
            $table->unsignedSmallInteger('access_days')->default(30);  // lama akses baca setelah disetujui
            $table->string('scope', 20)->default('all');              // all|documents|wills
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();

            $table->index(['owner_person_id', 'revoked_at']);
            $table->index('contact_user_id');
        });
        DB::statement("ALTER TABLE legacy_contacts ADD CONSTRAINT legacy_contacts_role_chk CHECK (role IN ('trustee','executor','emergency'))");
        DB::statement("ALTER TABLE legacy_contacts ADD CONSTRAINT legacy_contacts_policy_chk CHECK (activation_policy IN ('auto_after_wait','manual_approval'))");
        DB::statement("ALTER TABLE legacy_contacts ADD CONSTRAINT legacy_contacts_scope_chk CHECK (scope IN ('all','documents','wills'))");
        DB::statement('ALTER TABLE legacy_contacts ADD CONSTRAINT legacy_contacts_wait_chk CHECK (waiting_period_days BETWEEN 1 AND 90 AND access_days BETWEEN 1 AND 365)');
        DB::statement('CREATE UNIQUE INDEX legacy_contacts_active_unique ON legacy_contacts (owner_person_id, contact_user_id) WHERE revoked_at IS NULL');

        Schema::create('emergency_access_requests', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('legacy_contact_id')->constrained('legacy_contacts');
            $table->foreignUuid('requester_user_id')->constrained('users');
            $table->uuid('owner_user_id')->nullable();
            $table->uuid('owner_person_id');
            $table->text('reason');                                   // terenkripsi
            $table->string('scope', 20)->default('all');
            $table->string('status', 20)->default('pending');         // pending|approved|denied|cancelled|expired
            $table->timestampTz('requested_at')->useCurrent();
            $table->timestampTz('wait_until');
            $table->timestampTz('decided_at')->nullable();
            $table->uuid('decided_by_user_id')->nullable();           // null = otomatis oleh sistem
            $table->string('decision', 20)->nullable();               // owner|auto
            $table->timestampTz('access_expires_at')->nullable();
            $table->jsonb('granted')->nullable();                     // [{type,id,policy_id}] berbagi baca yang diberikan
            $table->timestampsTz();

            $table->index(['status', 'wait_until']);
            $table->index('requester_user_id');
            $table->index('owner_person_id');
        });
        DB::statement("ALTER TABLE emergency_access_requests ADD CONSTRAINT emergency_requests_status_chk CHECK (status IN ('pending','approved','denied','cancelled','expired'))");
        DB::statement("ALTER TABLE emergency_access_requests ADD CONSTRAINT emergency_requests_scope_chk CHECK (scope IN ('all','documents','wills'))");
        DB::statement("CREATE UNIQUE INDEX emergency_requests_open_unique ON emergency_access_requests (legacy_contact_id) WHERE status IN ('pending','approved')");

        // Riwayat/jejak akses darurat & rilis dokumen (append-only).
        Schema::create('emergency_access_events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('request_id')->constrained('emergency_access_requests');
            $table->string('event', 40);
            $table->uuid('actor_user_id')->nullable();                // null = sistem
            $table->jsonb('metadata')->nullable();
            $table->timestampTz('created_at')->useCurrent();

            $table->index(['request_id', 'created_at']);
        });

        foreach (['document_versions', 'will_versions', 'will_beneficiaries', 'emergency_access_events'] as $t) {
            DB::unprepared("CREATE TRIGGER {$t}_immutable BEFORE UPDATE OR DELETE ON {$t} FOR EACH ROW EXECUTE FUNCTION forbid_mutation()");
        }

        PermissionSeeder::grant('documents.view', 'Melihat dan mengunduh dokumen yang boleh diakses', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('documents.upload', 'Mengunggah dokumen dan versi baru', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('documents.manage', 'Mengelola dokumen rumah tangga', ['owner', 'admin']);
        PermissionSeeder::grant('will.manage', 'Membuat dan mengelola wasiat', ['owner']);
        // Izin baca khusus penerima berbagi/akses darurat (berbagi hanya berlaku untuk izin berakhiran .view).
        PermissionSeeder::grant('will.view', 'Membaca wasiat yang dibagikan (akses darurat)', ['owner']);
        PermissionSeeder::grant('legacy.manage', 'Mengelola kontak dan permintaan akses darurat', ['owner', 'admin', 'member']);
    }

    public function down(): void
    {
        Schema::dropIfExists('emergency_access_events');
        Schema::dropIfExists('emergency_access_requests');
        Schema::dropIfExists('legacy_contacts');
        Schema::dropIfExists('will_beneficiaries');
        Schema::dropIfExists('will_versions');
        Schema::dropIfExists('wills');
        Schema::dropIfExists('document_versions');
        Schema::dropIfExists('documents');
    }
};
