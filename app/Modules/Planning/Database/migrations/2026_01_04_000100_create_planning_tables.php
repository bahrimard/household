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
        // Kalender: milik rumah tangga (owner_user_id null) atau pribadi (owner_user_id terisi), selalu dalam satu rumah tangga.
        Schema::create('calendars', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('owner_user_id')->nullable()->constrained('users')->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('color', 7)->default('#0f766e');
            $table->string('visibility', 20)->default('household');   // household | private
            $table->boolean('is_default')->default(false);
            $table->timestampsTz();

            $table->index(['household_id', 'owner_user_id']);
        });
        DB::statement("ALTER TABLE calendars ADD CONSTRAINT calendars_visibility_chk CHECK (visibility IN ('household','private'))");
        DB::statement("ALTER TABLE calendars ADD CONSTRAINT calendars_household_visible_chk CHECK (owner_user_id IS NOT NULL OR visibility = 'household')");
        DB::statement('CREATE UNIQUE INDEX calendars_default_unique ON calendars (household_id) WHERE is_default AND owner_user_id IS NULL');

        Schema::create('events', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('calendar_id')->constrained('calendars')->cascadeOnDelete();
            $table->string('kind', 10)->default('event');              // event | task | agenda
            $table->string('title', 255);
            $table->text('description')->nullable();
            $table->timestampTz('starts_at');                            // UTC
            $table->timestampTz('ends_at')->nullable();                 // UTC; acara sehari penuh: awal hari berikutnya (eksklusif)
            $table->boolean('all_day')->default(false);
            $table->string('timezone', 64)->default('Asia/Jakarta');
            $table->string('location', 255)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('priority', 10)->default('normal');         // low | normal | high
            $table->string('status', 15)->default('scheduled');        // scheduled | cancelled | completed
            $table->timestampTz('completed_at')->nullable();
            $table->timestampTz('overdue_notified_at')->nullable();
            $table->string('recurrence_rule', 255)->nullable();        // subset RRULE
            $table->jsonb('exception_dates')->nullable();              // ["2026-03-01", ...] tanggal lokal kemunculan yang dikecualikan
            $table->boolean('visible_to_children')->default(false);
            $table->foreignUuid('responsible_person_id')->nullable()->constrained('persons')->nullOnDelete();
            $table->string('external_id', 255)->nullable();            // id acara Google Calendar
            $table->uuid('activity_id')->nullable();                    // activity_records (Media, tanpa FK)
            $table->foreignUuid('created_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampsTz();

            $table->index(['household_id', 'starts_at']);
            $table->index(['calendar_id', 'starts_at']);
            $table->index('activity_id');
        });
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_kind_chk CHECK (kind IN ('event','task','agenda'))");
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_status_chk CHECK (status IN ('scheduled','cancelled','completed'))");
        DB::statement("ALTER TABLE events ADD CONSTRAINT events_priority_chk CHECK (priority IN ('low','normal','high'))");
        DB::statement('ALTER TABLE events ADD CONSTRAINT events_range_chk CHECK (ends_at IS NULL OR ends_at >= starts_at)');
        DB::statement('CREATE UNIQUE INDEX events_external_unique ON events (calendar_id, external_id) WHERE external_id IS NOT NULL');

        Schema::create('event_participants', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('event_id')->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('person_id')->constrained('persons')->cascadeOnDelete();
            $table->string('rsvp', 10)->default('pending');            // pending | accepted | declined
            $table->timestampTz('responded_at')->nullable();
            $table->timestampsTz();

            $table->unique(['event_id', 'person_id']);
            $table->index('person_id');
        });
        DB::statement("ALTER TABLE event_participants ADD CONSTRAINT event_participants_rsvp_chk CHECK (rsvp IN ('pending','accepted','declined'))");

        // Pengingat: relatif terhadap acara (offset menit sebelum mulai) atau mandiri (remind_at mutlak).
        Schema::create('reminders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('household_id')->constrained('households')->cascadeOnDelete();
            $table->foreignUuid('event_id')->nullable()->constrained('events')->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();   // penerima
            $table->string('title', 255)->nullable();                                  // untuk pengingat mandiri
            $table->unsignedInteger('offset_minutes')->nullable();
            $table->timestampTz('remind_at')->nullable();
            $table->string('channel', 10)->default('in_app');                          // in_app | email
            $table->string('status', 15)->default('pending');                          // pending | sent | cancelled | missed
            $table->timestampTz('last_occurrence_at')->nullable();                     // kemunculan terakhir yang sudah diingatkan (acara berulang)
            $table->timestampTz('sent_at')->nullable();
            $table->timestampTz('acknowledged_at')->nullable();
            $table->timestampsTz();

            $table->index(['status', 'remind_at']);
            $table->index(['event_id', 'status']);
            $table->index('user_id');
        });
        DB::statement("ALTER TABLE reminders ADD CONSTRAINT reminders_channel_chk CHECK (channel IN ('in_app','email'))");
        DB::statement("ALTER TABLE reminders ADD CONSTRAINT reminders_status_chk CHECK (status IN ('pending','sent','cancelled','missed'))");
        DB::statement('ALTER TABLE reminders ADD CONSTRAINT reminders_target_chk CHECK ((event_id IS NOT NULL AND offset_minutes IS NOT NULL) OR remind_at IS NOT NULL)');
        DB::statement('ALTER TABLE reminders ADD CONSTRAINT reminders_offset_chk CHECK (offset_minutes IS NULL OR offset_minutes <= 40320)');

        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignUuid('household_id')->nullable()->constrained('households')->nullOnDelete();
            $table->string('type', 100);
            $table->string('title', 255);
            $table->text('body');
            $table->jsonb('data')->nullable();
            $table->string('url', 500)->nullable();
            $table->timestampTz('read_at')->nullable();
            $table->timestampsTz();

            $table->index(['user_id', 'read_at', 'created_at']);
        });

        // Preferensi pengguna untuk modul ini: email notifikasi (opsional) dan target sinkron Google Calendar.
        Schema::create('planning_user_settings', function (Blueprint $table) {
            $table->foreignUuid('user_id')->primary()->constrained('users')->cascadeOnDelete();
            $table->boolean('email_enabled')->default(false);
            $table->foreignUuid('google_household_id')->nullable()->constrained('households')->nullOnDelete();
            $table->timestampTz('google_last_synced_at')->nullable();
            $table->timestampsTz();
        });

        $adults = ['owner', 'admin', 'member'];
        PermissionSeeder::grant('calendar.view', 'Melihat kalender dan agenda', ['owner', 'admin', 'member', 'child']);
        PermissionSeeder::grant('calendar.manage', 'Membuat dan mengubah acara, tugas, serta pengingat', $adults);
    }

    public function down(): void
    {
        Schema::dropIfExists('planning_user_settings');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('event_participants');
        Schema::dropIfExists('events');
        Schema::dropIfExists('calendars');
    }
};
