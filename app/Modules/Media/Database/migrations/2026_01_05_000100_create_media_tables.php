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
        // Penyedia penyimpanan per rumah tangga (abstraksi vendor, PRD §12.6). Konfigurasi disimpan terenkripsi (cast model).
        Schema::create('storage_providers', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('kind', 10);                 // local | s3
            $table->text('config')->nullable();         // JSON terenkripsi (kunci akses, bucket, dst.)
            $table->boolean('is_default')->default(false);
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();
        });
        DB::statement("ALTER TABLE storage_providers ADD CONSTRAINT storage_providers_kind_chk CHECK (kind IN ('local','s3'))");
        DB::statement('CREATE UNIQUE INDEX storage_providers_default_unique ON storage_providers (household_id) WHERE is_default');

        // Catatan aktivitas keluarga (liburan, acara, dst.) yang menjadi poros referensi silang (PRD §12.4, §14.2).
        Schema::create('activity_records', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('title', 255);
            $table->string('kind', 20)->default('event');   // vacation | event | school | medical | maintenance | religious | other
            $table->text('description')->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->uuid('event_id')->nullable();           // events (Planning, tanpa FK)
            $table->string('status', 15)->default('planned'); // planned | ongoing | completed | cancelled
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['household_id', 'starts_on']);
            $table->index('event_id');
        });
        DB::statement("ALTER TABLE activity_records ADD CONSTRAINT activity_records_kind_chk CHECK (kind IN ('vacation','event','school','medical','maintenance','religious','other'))");
        DB::statement("ALTER TABLE activity_records ADD CONSTRAINT activity_records_status_chk CHECK (status IN ('planned','ongoing','completed','cancelled'))");
        DB::statement('ALTER TABLE activity_records ADD CONSTRAINT activity_records_dates_chk CHECK (ends_on IS NULL OR ends_on >= starts_on)');

        Schema::create('activity_participants', function (Blueprint $table) {
            $table->foreignUuid('activity_id')->constrained('activity_records')->cascadeOnDelete();
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->primary(['activity_id', 'person_id']);
            $table->index('person_id');
        });

        Schema::create('activity_places', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('activity_id')->constrained('activity_records')->cascadeOnDelete();
            $table->string('name', 255);
            $table->decimal('lat', 10, 7)->nullable();
            $table->decimal('lng', 10, 7)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestampsTz();

            $table->index('activity_id');
        });
        DB::statement('ALTER TABLE activity_places ADD CONSTRAINT activity_places_lat_chk CHECK (lat IS NULL OR lat BETWEEN -90 AND 90)');
        DB::statement('ALTER TABLE activity_places ADD CONSTRAINT activity_places_lng_chk CHECK (lng IS NULL OR lng BETWEEN -180 AND 180)');

        Schema::create('media_assets', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('owner_person_id')->constrained('persons');
            $table->foreignUuid('uploaded_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('type', 10);                  // photo | video | audio | document | other
            $table->string('disk', 60);
            $table->string('path', 500);                 // nama acak; bukan nama asli
            $table->string('thumb_path', 500)->nullable();
            $table->string('original_name', 255);
            $table->text('caption')->nullable();
            $table->string('mime', 120);
            $table->unsignedBigInteger('size');
            $table->char('sha256', 64);
            $table->timestampTz('captured_at')->nullable();
            $table->string('status', 15)->default('ready'); // uploading | ready | quarantined | failed
            $table->string('classification', 20)->default('shared');
            $table->foreignUuid('storage_provider_id')->nullable()->constrained('storage_providers')->nullOnDelete();
            $table->foreignUuid('activity_id')->nullable()->constrained('activity_records')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['household_id', 'sha256']);
            $table->index(['household_id', 'captured_at']);
            $table->index(['household_id', 'type']);
            $table->index('owner_person_id');
            $table->index('activity_id');
        });
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_type_chk CHECK (type IN ('photo','video','audio','document','other'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_status_chk CHECK (status IN ('uploading','ready','quarantined','failed'))");
        DB::statement("ALTER TABLE media_assets ADD CONSTRAINT media_assets_classification_chk CHECK (classification IN ('shared','restricted','private','highly_sensitive'))");

        Schema::create('media_metadata', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('media_asset_id')->unique()->constrained('media_assets')->cascadeOnDelete();
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->unsignedInteger('duration_seconds')->nullable();
            $table->jsonb('exif')->nullable();           // daftar putih tanpa GPS
            $table->decimal('gps_lat', 10, 7)->nullable(); // disimpan sengaja; hanya tampil ke pemilik
            $table->decimal('gps_lng', 10, 7)->nullable();
            $table->timestampsTz();
        });

        Schema::create('albums', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index('household_id');
        });

        Schema::create('album_items', function (Blueprint $table) {
            $table->foreignUuid('album_id')->constrained('albums')->cascadeOnDelete();
            $table->foreignUuid('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->unsignedInteger('position')->default(0);
            $table->timestampTz('added_at')->useCurrent();
            $table->primary(['album_id', 'media_asset_id']);
        });

        // Cermin berbagi eksplisit (kebijakan sebenarnya di modul Access) agar daftar galeri dapat difilter lewat SQL.
        Schema::create('media_shares', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->uuid('policy_id')->nullable();
            $table->foreignUuid('shared_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->unique(['media_asset_id', 'person_id']);
            $table->index('person_id');
        });

        Schema::create('media_external_links', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('media_asset_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->foreignUuid('activity_id')->nullable()->constrained('activity_records')->nullOnDelete();
            $table->string('provider', 20);              // youtube | youtube_live
            $table->string('external_id', 255);
            $table->string('url', 500);
            $table->string('privacy', 10)->default('private');
            $table->string('status', 15)->default('ready'); // processing | ready | failed | live | ended
            $table->string('title', 255)->nullable();
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['household_id', 'activity_id']);
            $table->index('media_asset_id');
        });
        DB::statement("ALTER TABLE media_external_links ADD CONSTRAINT media_external_links_provider_chk CHECK (provider IN ('youtube','youtube_live'))");
        DB::statement("ALTER TABLE media_external_links ADD CONSTRAINT media_external_links_privacy_chk CHECK (privacy IN ('private','unlisted','public'))");

        Schema::create('upload_jobs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('media_asset_id')->constrained('media_assets')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('target', 20)->default('youtube');
            $table->string('status', 15)->default('queued');  // queued | processing | done | failed
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->unsignedSmallInteger('max_attempts')->default(3);
            $table->text('last_error')->nullable();
            $table->jsonb('params')->nullable();               // title, description, privacy
            $table->uuid('external_link_id')->nullable();
            $table->timestampTz('next_attempt_at')->nullable();
            $table->timestampTz('started_at')->nullable();
            $table->timestampTz('finished_at')->nullable();
            $table->timestampsTz();

            $table->index(['household_id', 'status']);
            $table->index('media_asset_id');
        });
        DB::statement("ALTER TABLE upload_jobs ADD CONSTRAINT upload_jobs_status_chk CHECK (status IN ('queued','processing','done','failed'))");

        PermissionSeeder::grant('media.view', 'Melihat galeri dan media', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('media.upload', 'Mengunggah media', ['owner', 'admin', 'member']);
        PermissionSeeder::grant('media.manage', 'Mengelola media, album, dan penyimpanan', ['owner', 'admin']);
        PermissionSeeder::grant('activities.view', 'Melihat aktivitas keluarga', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('activities.manage', 'Membuat dan mengelola aktivitas keluarga', ['owner', 'admin', 'member']);
    }

    public function down(): void
    {
        Schema::dropIfExists('upload_jobs');
        Schema::dropIfExists('media_external_links');
        Schema::dropIfExists('media_shares');
        Schema::dropIfExists('album_items');
        Schema::dropIfExists('albums');
        Schema::dropIfExists('media_metadata');
        Schema::dropIfExists('media_assets');
        Schema::dropIfExists('activity_places');
        Schema::dropIfExists('activity_participants');
        Schema::dropIfExists('activity_records');
        Schema::dropIfExists('storage_providers');
    }
};
