<?php

declare(strict_types=1);

namespace Tests\Feature\Planning;

use App\Modules\Planning\Application\CalendarProvisioner;
use App\Modules\Planning\Application\EventService;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Modules\Planning\Models\AppNotification;
use App\Modules\Planning\Models\Calendar;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\EventParticipant;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

final class EventTest extends PlanningTestCase
{
    public function test_membuat_rumah_tangga_menyiapkan_kalender_keluarga_bawaan(): void
    {
        $cal = Calendar::query()->where('household_id', $this->household->id)->get();

        $this->assertCount(1, $cal);
        $this->assertNull($cal[0]->owner_user_id);
        $this->assertTrue($cal[0]->is_default);
        $this->assertSame('household', $cal[0]->visibility);
    }

    public function test_web_membuat_acara_menyimpan_waktu_utc_dan_mencatat_audit(): void
    {
        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-12T12:00']))
            ->assertRedirect();

        $event = Event::query()->firstOrFail();
        $this->assertSame('2026-12-12 03:00:00', $event->starts_at->format('Y-m-d H:i:s'), '10:00 WIB = 03:00 UTC');
        $this->assertSame('Asia/Jakarta', $event->timezone);
        $this->assertDatabaseHas('audit_logs', ['action' => 'planning.event_created', 'subject_id' => $event->id, 'household_id' => $this->household->id]);

        $this->actingAs($this->owner)->get('/calendar?view=list&date=2026-12-01')->assertOk()->assertSee('Arisan RT');
    }

    public function test_acara_sepanjang_hari_dan_tugas_tanpa_waktu_selesai(): void
    {
        $allDay = $this->makeEvent($this->owner, ['title' => 'Libur', 'all_day' => true, 'starts_at' => '2026-12-24', 'ends_at' => '2026-12-26']);
        $task = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Bayar pajak', 'ends_at' => null]);

        $this->assertTrue($allDay->all_day);
        $this->assertSame('2026-12-23 17:00:00', $allDay->starts_at->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-26 17:00:00', $allDay->ends_at->format('Y-m-d H:i:s'), 'akhir eksklusif: awal 27 Des lokal');
        $this->assertNull($task->ends_at);
    }

    public function test_validasi_waktu_selesai_sebelum_mulai_ditolak(): void
    {
        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['starts_at' => '2026-12-12T10:00', 'ends_at' => '2026-12-12T09:00']))
            ->assertSessionHasErrors('ends_at');
        $this->assertSame(0, Event::query()->count());
    }

    public function test_validasi_input_jahat_dan_zona_waktu_tidak_valid(): void
    {
        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['title' => '', 'timezone' => 'Mars/Olympus']))
            ->assertSessionHasErrors(['title', 'timezone']);
        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['kind' => 'rahasia']))->assertSessionHasErrors('kind');
        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['recurrence_freq' => 'HOURLY']))->assertSessionHasErrors('recurrence_freq');
    }

    public function test_judul_dengan_html_di_escape_pada_tampilan(): void
    {
        $event = $this->makeEvent($this->owner, ['title' => '<script>alert(1)</script>']);

        $this->actingAs($this->owner)->get('/calendar/events/'.$event->id)->assertOk()
            ->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;', false);
    }

    public function test_detail_acara_berulang_menampilkan_kalimat_bukan_rrule_mentah(): void
    {
        $event = $this->makeEvent($this->owner, [], null, RecurrenceRule::make('WEEKLY', count: 3));

        $this->actingAs($this->owner)->get('/calendar/events/'.$event->id)->assertOk()
            ->assertSee('Setiap minggu, 3 kali')->assertDontSee('FREQ=WEEKLY', false);
    }

    public function test_tampilan_bulan_menyediakan_titik_untuk_layar_kecil_dan_judul_untuk_layar_lebar(): void
    {
        $this->makeEvent($this->owner, ['title' => 'Arisan RT', 'starts_at' => '2026-12-10T19:00', 'ends_at' => '2026-12-10T21:00']);

        $this->actingAs($this->owner)->get('/calendar?view=month&date=2026-12-10')->assertOk()
            ->assertSee('Arisan RT')
            ->assertSee('sm:hidden', false)
            ->assertSee('1 acara', false)
            ->assertDontSee('min-w-[40rem]', false);
    }

    public function test_peserta_harus_anggota_rumah_tangga_yang_sama(): void
    {
        $other = World::user('Orang Luar');
        $outsider = World::personId($other);

        $this->expectException(DomainRuleViolation::class);
        $this->makeEvent($this->owner, ['participants' => [$outsider]]);
    }

    public function test_peserta_diundang_dan_menerima_notifikasi_lalu_rsvp(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Siti');
        $event = $this->makeEvent($this->owner, ['participants' => [World::personId($member)]]);

        $this->assertDatabaseHas('notifications', ['user_id' => $member->id, 'type' => 'planning.event_invited']);
        $this->assertSame(0, AppNotification::query()->where('user_id', $this->owner->id)->count(), 'pembuat tidak diberi tahu soal undangan sendiri');

        $this->actingAs($member)->post("/calendar/events/{$event->id}/rsvp", ['rsvp' => 'accepted'])->assertRedirect();

        $this->assertSame('accepted', EventParticipant::query()->where('event_id', $event->id)->value('rsvp'));
        $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->id, 'type' => 'planning.rsvp']);
    }

    public function test_bukan_peserta_tidak_dapat_rsvp(): void
    {
        $member = World::member($this->household, $this->owner, 'member');
        $event = $this->makeEvent($this->owner);

        $this->actingAs($member)->post("/calendar/events/{$event->id}/rsvp", ['rsvp' => 'accepted'])->assertSessionHasErrors('rsvp');
        $this->assertSame(0, EventParticipant::query()->count());
    }

    public function test_perubahan_waktu_acara_memberi_tahu_peserta(): void
    {
        $member = World::member($this->household, $this->owner, 'member');
        $event = $this->makeEvent($this->owner, ['participants' => [World::personId($member)]]);

        $this->actingAs($this->owner)->put("/calendar/events/{$event->id}", $this->payload(['title' => 'Makan malam keluarga', 'starts_at' => '2026-12-11T19:00', 'ends_at' => '2026-12-11T21:00', 'participants' => [World::personId($member)]]))
            ->assertRedirect();

        $this->assertDatabaseHas('notifications', ['user_id' => $member->id, 'type' => 'planning.event_updated']);
        $this->assertSame('2026-12-11 12:00:00', $event->refresh()->starts_at->format('Y-m-d H:i:s'));
    }

    public function test_ubah_acara_mengganti_peserta_dan_mempertahankan_rsvp_yang_tetap(): void
    {
        $a = World::member($this->household, $this->owner, 'member', 'Ani');
        $b = World::member($this->household, $this->owner, 'member', 'Budi');
        $event = $this->makeEvent($this->owner, ['participants' => [World::personId($a)]]);
        $this->actingAs($a)->post("/calendar/events/{$event->id}/rsvp", ['rsvp' => 'accepted']);

        app(EventService::class)->update($this->owner->id, $event, ['kind' => 'event', 'title' => 'X', 'starts_at' => '2026-12-10T19:00', 'ends_at' => '2026-12-10T21:00', 'timezone' => 'Asia/Jakarta', 'participants' => [World::personId($a), World::personId($b)]]);

        $this->assertSame('accepted', EventParticipant::query()->where('person_id', World::personId($a))->value('rsvp'));
        $this->assertSame('pending', EventParticipant::query()->where('person_id', World::personId($b))->value('rsvp'));
    }

    public function test_tugas_dicentang_dan_dibuka_kembali(): void
    {
        $task = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Servis AC', 'ends_at' => null]);

        $this->actingAs($this->owner)->post("/calendar/events/{$task->id}/complete", ['done' => 1])->assertRedirect();
        $task->refresh();
        $this->assertSame('completed', $task->status);
        $this->assertNotNull($task->completed_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'planning.task_completed', 'subject_id' => $task->id]);

        $this->actingAs($this->owner)->post("/calendar/events/{$task->id}/complete", ['done' => 0]);
        $this->assertSame('scheduled', $task->refresh()->status);
        $this->assertNull($task->completed_at);
    }

    public function test_penanggung_jawab_boleh_mencentang_tugas_tetapi_bukan_anggota_lain(): void
    {
        $assignee = World::member($this->household, $this->owner, 'member', 'Rina');
        $other = World::member($this->household, $this->owner, 'member', 'Joko');
        $task = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Beli galon', 'ends_at' => null, 'responsible_person_id' => World::personId($assignee)]);

        $this->actingAs($other)->post("/calendar/events/{$task->id}/complete", ['done' => 1])->assertForbidden();
        $this->assertSame('scheduled', $task->refresh()->status);

        $this->actingAs($assignee)->post("/calendar/events/{$task->id}/complete", ['done' => 1])->assertRedirect();
        $this->assertSame('completed', $task->refresh()->status);
    }

    public function test_acara_biasa_tidak_dapat_dicentang(): void
    {
        $event = $this->makeEvent($this->owner);

        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/complete", ['done' => 1])->assertSessionHasErrors('task');
    }

    public function test_tugas_berulang_dicentang_per_kemunculan(): void
    {
        $task = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Buang sampah', 'ends_at' => null, 'starts_at' => '2026-12-01T07:00'], rule: RecurrenceRule::parse('FREQ=DAILY'));

        $this->actingAs($this->owner)->post("/calendar/events/{$task->id}/complete", ['done' => 1, 'occurrence' => '2026-12-02'])->assertRedirect();

        $task->refresh();
        $this->assertSame('scheduled', $task->status, 'seri tidak ikut selesai');
        $this->assertSame(['2026-12-02'], $task->exception_dates);
    }

    public function test_acara_berulang_tampil_di_kalender_dan_dapat_dikecualikan(): void
    {
        $event = $this->makeEvent($this->owner, ['title' => 'Senam pagi', 'starts_at' => '2026-12-07T06:00', 'ends_at' => '2026-12-07T07:00'], rule: RecurrenceRule::parse('FREQ=WEEKLY;COUNT=3'));

        $page = $this->actingAs($this->owner)->get('/calendar?view=list&date=2026-12-01')->assertOk();
        $page->assertSee('Senam pagi');
        $this->assertSame(3, substr_count($page->getContent(), 'Senam pagi'));

        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/exceptions", ['date' => '2026-12-14'])->assertRedirect();
        $page = $this->actingAs($this->owner)->get('/calendar?view=list&date=2026-12-01');
        $this->assertSame(2, substr_count($page->getContent(), 'Senam pagi'));

        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/exceptions", ['date' => '2026-12-14', 'restore' => 1]);
        $this->assertSame([], $event->refresh()->exception_dates);
    }

    public function test_pengecualian_pada_acara_tidak_berulang_atau_tanggal_ngawur_ditolak(): void
    {
        $single = $this->makeEvent($this->owner);
        $this->actingAs($this->owner)->post("/calendar/events/{$single->id}/exceptions", ['date' => '2026-12-10'])->assertSessionHasErrors('date');

        $rec = $this->makeEvent($this->owner, [], rule: RecurrenceRule::parse('FREQ=DAILY'));
        $this->actingAs($this->owner)->post("/calendar/events/{$rec->id}/exceptions", ['date' => '10-12-2026'])->assertSessionHasErrors('date');
    }

    public function test_tampilan_bulan_minggu_dan_agenda_dapat_dibuka(): void
    {
        $this->makeEvent($this->owner, ['title' => 'Rapat RT']);

        foreach (['month', 'week', 'list'] as $view) {
            $this->actingAs($this->owner)->get("/calendar?view={$view}&date=2026-12-10")->assertOk()->assertSee('Rapat RT');
        }
        $this->actingAs($this->owner)->get('/calendar?view=bukan&date=ngawur')->assertOk();
    }

    public function test_acara_berhari_banyak_tampil_di_setiap_hari_pada_tampilan_minggu(): void
    {
        $this->makeEvent($this->owner, ['title' => 'Liburan Bali', 'all_day' => true, 'starts_at' => '2026-12-08', 'ends_at' => '2026-12-10']);

        $page = $this->actingAs($this->owner)->get('/calendar?view=week&date=2026-12-09');
        $this->assertSame(3, substr_count($page->getContent(), 'Liburan Bali'));
    }

    public function test_menghapus_acara_membersihkan_peserta_dan_pengingat_serta_diaudit(): void
    {
        $member = World::member($this->household, $this->owner, 'member');
        $event = $this->makeEvent($this->owner, ['participants' => [World::personId($member)]]);
        $this->actingAs($member)->post("/calendar/events/{$event->id}/reminders", ['offset_minutes' => 30, 'channel' => 'in_app']);

        $this->actingAs($this->owner)->delete("/calendar/events/{$event->id}")->assertRedirect(route('calendar.index'));

        $this->assertSame(0, Event::query()->count());
        $this->assertSame(0, EventParticipant::query()->count());
        $this->assertSame(0, DB::table('reminders')->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'planning.event_deleted', 'subject_id' => $event->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $member->id, 'type' => 'planning.event_cancelled']);
    }

    // ---- keamanan ----

    public function test_idor_acara_rumah_tangga_lain_tidak_dapat_dilihat_diubah_atau_dihapus(): void
    {
        $stranger = World::user('Tetangga');
        $strangerHousehold = World::household($stranger, ['name' => 'Keluarga Tetangga']);
        $secret = $this->makeEvent($stranger, ['title' => 'Rahasia Tetangga'], $strangerHousehold);

        $this->actingAs($this->owner)->get("/calendar/events/{$secret->id}")->assertNotFound();
        $this->actingAs($this->owner)->get("/calendar/events/{$secret->id}/edit")->assertNotFound();
        $this->actingAs($this->owner)->put("/calendar/events/{$secret->id}", $this->payload(['title' => 'Diretas']))->assertNotFound();
        $this->actingAs($this->owner)->delete("/calendar/events/{$secret->id}")->assertNotFound();
        $this->actingAs($this->owner)->post("/calendar/events/{$secret->id}/rsvp", ['rsvp' => 'accepted'])->assertNotFound();
        $this->actingAs($this->owner)->post("/calendar/events/{$secret->id}/reminders", ['offset_minutes' => 5, 'channel' => 'in_app'])->assertNotFound();

        $this->assertSame('Rahasia Tetangga', $secret->refresh()->title);
        $this->actingAs($this->owner)->get('/calendar?view=list&date=2026-12-01')->assertDontSee('Rahasia Tetangga');
    }

    public function test_idor_kalender_rumah_tangga_lain_tidak_dapat_dipakai_untuk_acara(): void
    {
        $stranger = World::user('Tetangga');
        $strangerHousehold = World::household($stranger);
        $foreign = Calendar::query()->where('household_id', $strangerHousehold->id)->firstOrFail();

        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['calendar_id' => $foreign->id]))->assertSessionHasErrors('calendar_id');
        $this->assertSame(0, Event::query()->where('calendar_id', $foreign->id)->count());

        $this->actingAs($this->owner)->delete("/calendar/calendars/{$foreign->id}")->assertNotFound();
    }

    public function test_peserta_dari_rumah_tangga_lain_ditolak_lewat_web(): void
    {
        $stranger = World::user('Tetangga');
        World::household($stranger);

        $this->actingAs($this->owner)->post('/calendar/events', $this->payload(['participants' => [World::personId($stranger)]]))->assertSessionHasErrors('participants');
    }

    public function test_pengguna_tanpa_keanggotaan_tidak_dapat_membuka_kalender(): void
    {
        $loner = World::user('Sendirian');

        $this->actingAs($loner)->get('/calendar')->assertRedirect(route('households.create'));
    }

    public function test_peran_tanpa_izin_manage_ditolak_membuat_acara(): void
    {
        $child = World::member($this->household, $this->owner, 'child', 'Anak');

        $this->actingAs($child)->post('/calendar/events', $this->payload())->assertForbidden();
        $this->actingAs($child)->get('/calendar/events/create')->assertForbidden();
        $this->assertSame(0, Event::query()->count());
    }

    public function test_anak_hanya_melihat_acara_yang_diikuti_atau_ditandai_tampil(): void
    {
        $child = World::member($this->household, $this->owner, 'child', 'Anak');
        $this->makeEvent($this->owner, ['title' => 'Rapat Dewasa']);
        $this->makeEvent($this->owner, ['title' => 'Piknik Keluarga', 'visible_to_children' => true]);
        $this->makeEvent($this->owner, ['title' => 'Les Piano', 'participants' => [World::personId($child)]]);

        $page = $this->actingAs($child)->get('/calendar?view=list&date=2026-12-01')->assertOk();
        $page->assertSee('Piknik Keluarga')->assertSee('Les Piano')->assertDontSee('Rapat Dewasa');

        $hidden = Event::query()->where('title', 'Rapat Dewasa')->firstOrFail();
        $this->actingAs($child)->get("/calendar/events/{$hidden->id}")->assertNotFound();
    }

    public function test_anak_dapat_rsvp_pada_acara_yang_diikutinya(): void
    {
        $child = World::member($this->household, $this->owner, 'child', 'Anak');
        $event = $this->makeEvent($this->owner, ['participants' => [World::personId($child)]]);

        $this->actingAs($child)->post("/calendar/events/{$event->id}/rsvp", ['rsvp' => 'accepted'])->assertRedirect();
        $this->assertSame('accepted', EventParticipant::query()->where('event_id', $event->id)->value('rsvp'));
        $this->actingAs($child)->put("/calendar/events/{$event->id}", $this->payload())->assertForbidden();
    }

    public function test_kalender_pribadi_tidak_terlihat_oleh_anggota_lain_termasuk_admin(): void
    {
        $admin = World::member($this->household, $this->owner, 'admin', 'Admin');
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $personal = app(CalendarProvisioner::class)->personal($member->id, $this->household->id);
        $event = $this->makeEvent($member, ['title' => 'Dokter Pribadi', 'calendar_id' => $personal->id]);

        $this->actingAs($member)->get("/calendar/events/{$event->id}")->assertOk()->assertSee('Dokter Pribadi');
        $this->actingAs($admin)->get("/calendar/events/{$event->id}")->assertNotFound();
        $this->actingAs($this->owner)->get('/calendar?view=list&date=2026-12-01')->assertDontSee('Dokter Pribadi');
        $this->actingAs($admin)->delete("/calendar/events/{$event->id}")->assertNotFound();
    }

    public function test_kalender_pribadi_orang_lain_tidak_dapat_dipakai_membuat_acara(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $personal = app(CalendarProvisioner::class)->personal($member->id, $this->household->id);

        $this->expectException(AuthorizationException::class);
        $this->makeEvent($this->owner, ['calendar_id' => $personal->id]);
    }

    public function test_anggota_tidak_dapat_mengubah_acara_orang_lain_tetapi_admin_dapat_di_kalender_keluarga(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $other = World::member($this->household, $this->owner, 'member', 'Dedi');
        $admin = World::member($this->household, $this->owner, 'admin', 'Admin');
        $event = $this->makeEvent($member, ['title' => 'Milik Rani']);

        $this->actingAs($other)->put("/calendar/events/{$event->id}", $this->payload(['title' => 'Diubah Dedi']))->assertForbidden();
        $this->actingAs($other)->delete("/calendar/events/{$event->id}")->assertForbidden();
        $this->assertSame('Milik Rani', $event->refresh()->title);

        $this->actingAs($admin)->put("/calendar/events/{$event->id}", $this->payload(['title' => 'Diubah Admin']))->assertRedirect();
        $this->assertSame('Diubah Admin', $event->refresh()->title);
    }

    public function test_anggota_yang_dikeluarkan_kehilangan_akses_seketika(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);
        $this->actingAs($member)->get("/calendar/events/{$event->id}")->assertOk();

        DB::table('household_members')->where('person_id', World::personId($member))->update(['status' => 'removed']);
        app('auth')->forgetGuards();

        $this->actingAs($member)->get("/calendar/events/{$event->id}")->assertRedirect(route('households.create'));
    }

    public function test_hanya_pemilik_atau_admin_membuat_kalender_keluarga(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');

        $this->actingAs($member)->post('/calendar/calendars', ['name' => 'Sekolah', 'color' => '#112233', 'scope' => 'household'])->assertForbidden();
        $this->actingAs($member)->post('/calendar/calendars', ['name' => 'Olahraga', 'color' => '#112233', 'scope' => 'personal'])->assertRedirect();
        $this->actingAs($this->owner)->post('/calendar/calendars', ['name' => 'Sekolah', 'color' => '#112233', 'scope' => 'household'])->assertRedirect();

        $this->assertSame(2, Calendar::query()->where('household_id', $this->household->id)->where('is_default', false)->count());
        $this->actingAs($this->owner)->post('/calendar/calendars', ['name' => 'Warna', 'color' => 'merah', 'scope' => 'household'])->assertSessionHasErrors('color');
    }

    public function test_kalender_bawaan_tidak_dapat_dihapus_dan_kalender_biasa_ikut_menghapus_acaranya(): void
    {
        $default = Calendar::query()->where('household_id', $this->household->id)->where('is_default', true)->firstOrFail();
        $this->actingAs($this->owner)->delete("/calendar/calendars/{$default->id}")->assertSessionHasErrors('calendar');

        $custom = Calendar::query()->create(['household_id' => $this->household->id, 'name' => 'Sekolah', 'color' => '#112233', 'visibility' => 'household']);
        $this->makeEvent($this->owner, ['calendar_id' => $custom->id]);
        $this->actingAs($this->owner)->delete("/calendar/calendars/{$custom->id}")->assertRedirect();
        $this->assertSame(0, Event::query()->count());
    }

    public function test_service_menolak_pengubahan_tanpa_hak_meski_controller_dilewati(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);

        $this->expectException(AuthorizationException::class);
        app(EventService::class)->delete($member->id, $event);
    }
}
