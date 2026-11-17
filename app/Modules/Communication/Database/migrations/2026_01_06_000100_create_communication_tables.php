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
        // Percakapan: keanggotaan EKSPLISIT (conversation_members). Direct/group wajib punya household_id
        // (pemeriksaan keanggotaan rumah tangga dilakukan saat baca, bukan hanya saat tulis).
        Schema::create('conversations', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->nullable()->constrained('households')->cascadeOnDelete();
            $table->string('type', 20);                 // direct | group | household
            $table->string('title', 150)->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('last_message_at')->nullable();
            $table->timestampsTz();

            $table->index(['household_id', 'type']);
        });
        DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_type_chk CHECK (type IN ('direct','group','household'))");
        DB::statement("ALTER TABLE conversations ADD CONSTRAINT conversations_household_chk CHECK (type <> 'household' OR household_id IS NOT NULL)");
        DB::statement("CREATE UNIQUE INDEX conversations_household_unique ON conversations (household_id) WHERE type = 'household'");

        Schema::create('conversation_members', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('role', 20)->default('member');   // admin | member
            $table->timestampTz('joined_at')->useCurrent();
            $table->timestampTz('left_at')->nullable();
            $table->timestampTz('last_read_at')->nullable();
            $table->uuid('last_read_message_id')->nullable();   // penanda baca berbasis id pesan (UUIDv7 berurutan waktu)
            $table->timestampsTz();

            $table->index(['user_id', 'left_at']);
        });
        DB::statement("ALTER TABLE conversation_members ADD CONSTRAINT conversation_members_role_chk CHECK (role IN ('admin','member'))");
        DB::statement('CREATE UNIQUE INDEX conversation_members_active_unique ON conversation_members (conversation_id, user_id) WHERE left_at IS NULL');

        // Isi pesan terenkripsi at-rest (cast `encrypted` pada model).
        Schema::create('messages', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('conversation_id')->constrained('conversations')->cascadeOnDelete();
            $table->foreignUuid('sender_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('reply_to_id')->nullable();
            $table->text('body');
            $table->timestampTz('edited_at')->nullable();
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['conversation_id', 'id']);
            $table->index(['conversation_id', 'created_at']);
        });
        Schema::table('messages', function (Blueprint $table) {
            $table->foreign('reply_to_id')->references('id')->on('messages')->nullOnDelete();
        });

        // Berkas lampiran disimpan modul Media (media_asset_id); nama/mime disalin untuk tampilan.
        Schema::create('message_attachments', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('message_id')->constrained('messages')->cascadeOnDelete();
            $table->uuid('media_asset_id');
            $table->text('file_name');                  // terenkripsi
            $table->string('mime', 150);
            $table->unsignedBigInteger('size_bytes')->default(0);
            $table->timestampTz('created_at')->useCurrent();

            $table->index('message_id');
        });

        // Catatan rahasia: judul & isi terenkripsi; hanya pemilik (person). Berbagi lewat data_sharing_policies (modul Access).
        Schema::create('private_notes', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('owner_person_id')->constrained('persons')->cascadeOnDelete();
            $table->foreignUuid('household_id')->nullable()->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('title');                      // terenkripsi
            $table->text('body');                       // terenkripsi
            $table->string('classification', 20)->default('private'); // private | highly_sensitive
            $table->boolean('pinned')->default(false);
            $table->string('passcode_hash')->nullable(); // passcode kedua (hash) untuk membuka catatan "rahasia"
            $table->timestampsTz();
            $table->softDeletesTz();

            $table->index(['owner_person_id', 'pinned', 'updated_at']);
        });
        DB::statement("ALTER TABLE private_notes ADD CONSTRAINT private_notes_classification_chk CHECK (classification IN ('private','highly_sensitive'))");

        // Kebijakan obrolan anak: ditetapkan wali, ditegakkan server.
        Schema::create('child_chat_policies', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('child_person_id')->constrained('persons')->cascadeOnDelete();
            $table->string('policy', 20);               // allowed | restricted | disabled
            $table->uuid('set_by_user_id')->nullable();
            $table->timestampsTz();

            $table->unique(['household_id', 'child_person_id']);
        });
        DB::statement("ALTER TABLE child_chat_policies ADD CONSTRAINT child_chat_policies_chk CHECK (policy IN ('allowed','restricted','disabled'))");

        PermissionSeeder::grant('chat.use', 'Memakai obrolan keluarga', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('notes.use', 'Mengelola catatan rahasia milik sendiri', ['owner', 'admin', 'member', 'child']);
        // Izin baca khusus penerima berbagi (berbagi eksplisit hanya berlaku untuk izin berakhiran .view).
        PermissionSeeder::grant('notes.view', 'Membaca catatan rahasia yang dibagikan kepada Anda', ['owner', 'admin', 'member', 'child']);
    }

    public function down(): void
    {
        Schema::dropIfExists('child_chat_policies');
        Schema::dropIfExists('private_notes');
        Schema::dropIfExists('message_attachments');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversation_members');
        Schema::dropIfExists('conversations');
    }
};
