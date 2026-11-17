<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Person: identitas individu. Terpisah dari akun (user), relasi, dan rumah tangga (PRD §5.1).
        Schema::create('persons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('full_name');
            $table->string('nickname', 80)->nullable();
            $table->string('gender', 20)->nullable();
            $table->date('birth_date')->nullable();
            $table->date('death_date')->nullable();
            $table->boolean('is_deceased')->default(false);
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index('full_name');
        });

        Schema::create('person_user_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('person_id')->unique()->constrained('persons')->cascadeOnDelete();
            $table->foreignUuid('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->timestampTz('linked_at')->useCurrent();
        });

        Schema::create('households', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->text('description')->nullable();
            $table->text('address')->nullable();
            $table->string('postal_code', 16)->nullable();
            $table->string('regional', 100)->nullable();
            $table->string('state', 100)->nullable();
            $table->char('country_code', 2)->default('ID');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->char('base_currency', 3)->default('IDR');          // ISO 4217
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->string('status', 20)->default('active');            // active | archived
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
            $table->softDeletesTz();
        });

        // Keanggotaan rumah tangga: terpisah dari relasi keluarga dan dari kepemilikan aset.
        Schema::create('household_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->foreignUuid('role_id')->constrained('roles');
            $table->string('status', 20)->default('active');            // active | left | removed
            $table->timestampTz('joined_at')->useCurrent();
            $table->timestampTz('left_at')->nullable();
            $table->foreignUuid('added_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['household_id', 'status']);
            $table->index(['person_id', 'status']);
        });
        DB::statement("CREATE UNIQUE INDEX household_members_active_unique ON household_members (household_id, person_id) WHERE status = 'active'");
        DB::statement("ALTER TABLE household_members ADD CONSTRAINT household_members_status_chk CHECK (status IN ('active','left','removed'))");

        Schema::create('relationship_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('key', 60);
            $table->string('label', 80);            // dari sudut pandang from → to: "A adalah <label> dari B"
            $table->string('inverse_label', 80);    // dari sudut pandang to → from
            $table->boolean('is_symmetric')->default(false);
            $table->boolean('is_parental')->default(false); // from adalah orang tua/wali yang membentuk silsilah ke bawah
            $table->string('category', 20);          // biological | legal | social | guardianship | other
            $table->foreignUuid('household_id')->nullable()->constrained('households')->cascadeOnDelete(); // tipe kustom
            $table->boolean('is_custom')->default(false);
            $table->unsignedSmallInteger('sort_order')->default(100);
            $table->timestampsTz();
        });
        DB::statement('CREATE UNIQUE INDEX relationship_types_key_unique ON relationship_types (key, COALESCE(household_id, \'00000000-0000-0000-0000-000000000000\'::uuid))');

        // Satu relasi = satu record; arah kebalikan diturunkan dari tipe sehingga tidak mungkin tak konsisten (PRD §5.2).
        Schema::create('relationships', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('from_person_id')->constrained('persons')->cascadeOnDelete();
            $table->foreignUuid('to_person_id')->constrained('persons')->cascadeOnDelete();
            $table->foreignUuid('relationship_type_id')->constrained('relationship_types');
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->string('status', 20)->default('active');                 // active | ended
            $table->string('verification_status', 20)->default('unverified'); // unverified | confirmed | disputed
            $table->foreignUuid('confirmed_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('confirmed_at')->nullable();
            $table->text('notes')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('from_person_id');
            $table->index('to_person_id');
        });
        DB::statement('ALTER TABLE relationships ADD CONSTRAINT relationships_not_self_chk CHECK (from_person_id <> to_person_id)');
        DB::statement('ALTER TABLE relationships ADD CONSTRAINT relationships_dates_chk CHECK (end_date IS NULL OR start_date IS NULL OR end_date >= start_date)');
        DB::statement("ALTER TABLE relationships ADD CONSTRAINT relationships_verification_chk CHECK (verification_status IN ('unverified','confirmed','disputed'))");

        Schema::create('household_invitations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('email');
            $table->string('role_key', 50)->default('member');
            // Relasi yang diusulkan: undangan mengambil sisi `relationship_as` (from|to) terhadap `relationship_person_id`.
            $table->foreignUuid('relationship_type_id')->nullable()->constrained('relationship_types')->nullOnDelete();
            $table->foreignUuid('relationship_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->string('relationship_as', 4)->nullable();
            $table->boolean('relationship_confirmed')->default(false); // dikonfirmasi penerima saat menerima undangan
            $table->boolean('auto_approve')->default(false);          // true bila pengundang adalah pemilik
            $table->char('token_hash', 64)->unique();  // hanya hash yang disimpan; token asli hanya ada di tautan email
            $table->string('status', 20)->default('pending'); // pending | awaiting_approval | accepted | rejected | revoked | expired
            $table->timestampTz('expires_at');
            $table->foreignUuid('invited_by_user_id')->constrained('users');
            $table->foreignUuid('accepted_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('accepted_at')->nullable();
            $table->foreignUuid('decided_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('decided_at')->nullable();
            $table->timestampsTz();

            $table->index(['household_id', 'status']);
        });

        $this->seedRelationshipTypes();
    }

    private function seedRelationshipTypes(): void
    {
        // key, label (from→to), inverse_label (to→from), symmetric, parental, category, sort
        $types = [
            ['spouse', 'Pasangan (suami/istri)', 'Pasangan (suami/istri)', true, false, 'legal', 10],
            ['biological_parent', 'Orang tua kandung', 'Anak kandung', false, true, 'biological', 20],
            ['adoptive_parent', 'Orang tua angkat', 'Anak angkat', false, true, 'legal', 30],
            ['step_parent', 'Orang tua tiri', 'Anak tiri', false, true, 'social', 40],
            ['guardian', 'Wali', 'Tanggungan', false, true, 'guardianship', 50],
            ['sibling', 'Saudara kandung/tiri', 'Saudara kandung/tiri', true, false, 'biological', 60],
            ['grandparent', 'Kakek/Nenek', 'Cucu', false, false, 'biological', 70],
            ['relative', 'Kerabat', 'Kerabat', true, false, 'social', 80],
        ];
        foreach ($types as [$key, $label, $inverse, $sym, $parental, $category, $sort]) {
            DB::table('relationship_types')->insert([
                'id' => (string) Str::uuid7(), 'key' => $key, 'label' => $label, 'inverse_label' => $inverse,
                'is_symmetric' => $sym, 'is_parental' => $parental, 'category' => $category,
                'is_custom' => false, 'sort_order' => $sort, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('household_invitations');
        Schema::dropIfExists('relationships');
        Schema::dropIfExists('relationship_types');
        Schema::dropIfExists('household_members');
        Schema::dropIfExists('households');
        Schema::dropIfExists('person_user_links');
        Schema::dropIfExists('persons');
    }
};
