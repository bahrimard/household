<?php

declare(strict_types=1);

namespace Tests\Feature\Planning;

use App\Modules\Planning\Application\ReminderDispatcher;
use App\Modules\Planning\Application\ReminderService;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Domain\RecurrenceRule;
use App\Modules\Planning\Mail\NotificationMail;
use App\Modules\Planning\Models\AppNotification;
use App\Modules\Planning\Models\Reminder;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\World;

final class ReminderTest extends PlanningTestCase
{
    private function at(string $utc): CarbonImmutable
    {
        return CarbonImmutable::parse($utc, 'UTC');
    }

    private function dispatch(string $utc): int
    {
        return app(ReminderDispatcher::class)->dispatchDue($this->at($utc));
    }

    public function test_pengingat_terkirim_tepat_sekali_walau_dijalankan_berulang(): void
    {
        // Acara 10 Des 19:00 WIB = 12:00 UTC; pengingat 60 menit sebelumnya = 11:00 UTC.
        $event = $this->makeEvent($this->owner);
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 60);

        $this->assertSame(0, $this->dispatch('2026-12-10 10:59:00'), 'belum jatuh tempo');
        $this->assertSame(1, $this->dispatch('2026-12-10 11:00:30'));
        $this->assertSame(0, $this->dispatch('2026-12-10 11:01:30'), 'idempoten');
        $this->assertSame(0, $this->dispatch('2026-12-10 11:30:00'));

        $notifications = AppNotification::query()->where('user_id', $this->owner->id)->where('type', 'planning.reminder')->get();
        $this->assertCount(1, $notifications);
        $this->assertStringContainsString('Makan malam keluarga', $notifications[0]->title);
        $this->assertStringContainsString('19:00', $notifications[0]->body, 'waktu pada zona waktu penerima (WIB)');
        $this->assertSame('/calendar/events/'.$event->id, $notifications[0]->url);
        $this->assertSame('sent', Reminder::query()->firstOrFail()->status);
    }

    public function test_pengingat_dikirim_hanya_ke_pemiliknya(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);
        app(ReminderService::class)->addToEvent($member->id, $event, 0);

        $this->assertSame(1, $this->dispatch('2026-12-10 12:00:10'));
        $this->assertSame(1, AppNotification::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, AppNotification::query()->where('user_id', $this->owner->id)->count());
    }

    public function test_dua_proses_bersamaan_tidak_menggandakan_karena_klaim_atomik(): void
    {
        $event = $this->makeEvent($this->owner);
        $reminder = app(ReminderService::class)->addToEvent($this->owner->id, $event, 0);

        // Simulasi proses lain yang sudah mengklaim pengingat ini sebelum kita.
        DB::table('reminders')->where('id', $reminder->id)->update(['status' => 'sent', 'sent_at' => now()]);

        $this->assertSame(0, $this->dispatch('2026-12-10 12:00:10'));
        $this->assertSame(0, AppNotification::query()->count());
    }

    public function test_pengingat_yang_terlewat_lama_ditandai_missed_dan_tidak_dikirim(): void
    {
        $event = $this->makeEvent($this->owner);
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 0);

        $this->assertSame(0, $this->dispatch('2026-12-12 12:00:00'));
        $this->assertSame('missed', Reminder::query()->firstOrFail()->status);
    }

    public function test_pengingat_mandiri_dikirim_sekali(): void
    {
        $this->travelTo(now()->setDate(2026, 11, 16));
        $remindAt = CarbonImmutable::now('UTC')->addHours(2);
        app(ReminderService::class)->addStandalone($this->owner->id, $this->household->id, 'Bayar listrik', $remindAt);

        $this->assertSame(0, app(ReminderDispatcher::class)->dispatchDue($remindAt->subMinute()));
        $this->assertSame(1, app(ReminderDispatcher::class)->dispatchDue($remindAt->addMinute()));
        $this->assertSame(0, app(ReminderDispatcher::class)->dispatchDue($remindAt->addMinutes(2)));
        $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->id, 'title' => 'Pengingat: Bayar listrik']);
    }

    public function test_pengingat_mandiri_di_masa_lalu_atau_kanal_ngawur_ditolak(): void
    {
        $svc = app(ReminderService::class);

        try {
            $svc->addStandalone($this->owner->id, $this->household->id, 'Lampau', CarbonImmutable::now('UTC')->subHour());
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('remind_at', $e->field);
        }

        $this->expectException(DomainRuleViolation::class);
        $svc->addStandalone($this->owner->id, $this->household->id, 'X', CarbonImmutable::now('UTC')->addHour(), 'sms');
    }

    public function test_acara_berulang_mengingatkan_tiap_kemunculan_masing_masing_sekali(): void
    {
        // Harian 07:00 WIB = 00:00 UTC mulai 1 Des; pengingat 30 menit sebelum.
        $event = $this->makeEvent($this->owner, ['title' => 'Senam', 'starts_at' => '2026-12-01T07:00', 'ends_at' => '2026-12-01T08:00'], rule: RecurrenceRule::parse('FREQ=DAILY'));
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 30);

        $this->assertSame(1, $this->dispatch('2026-11-30 23:31:00'), 'kemunculan 1 Des 00:00 UTC');
        $this->assertSame(0, $this->dispatch('2026-11-30 23:45:00'));
        $this->assertSame(0, $this->dispatch('2026-12-01 10:00:00'));
        $this->assertSame(1, $this->dispatch('2026-12-01 23:31:00'), 'kemunculan 2 Des');
        $this->assertSame(0, $this->dispatch('2026-12-01 23:32:00'));

        $this->assertSame(2, AppNotification::query()->where('type', 'planning.reminder')->count());
        $this->assertSame('pending', Reminder::query()->firstOrFail()->status, 'pengingat berulang tetap aktif');
    }

    public function test_acara_berulang_yang_dikecualikan_tidak_diingatkan(): void
    {
        $event = $this->makeEvent($this->owner, ['starts_at' => '2026-12-01T07:00', 'ends_at' => '2026-12-01T08:00'], rule: RecurrenceRule::parse('FREQ=DAILY'));
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 0);
        $event->update(['exception_dates' => ['2026-12-02']]);

        $this->assertSame(0, $this->dispatch('2026-12-02 00:00:10'), 'kemunculan 2 Des dikecualikan');
        $this->assertSame(1, $this->dispatch('2026-12-03 00:00:10'));
    }

    public function test_pengingat_untuk_acara_yang_tidak_lagi_terlihat_dibatalkan_tanpa_bocor(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);
        app(ReminderService::class)->addToEvent($member->id, $event, 0);

        DB::table('household_members')->where('person_id', World::personId($member))->update(['status' => 'removed']);

        $this->assertSame(0, $this->dispatch('2026-12-10 12:00:10'));
        $this->assertSame('cancelled', Reminder::query()->firstOrFail()->status);
        $this->assertSame(0, AppNotification::query()->where('user_id', $member->id)->count());
    }

    public function test_acara_dibatalkan_atau_tugas_selesai_tidak_diingatkan(): void
    {
        $event = $this->makeEvent($this->owner);
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 0);
        $event->update(['status' => 'cancelled']);

        $this->assertSame(0, $this->dispatch('2026-12-10 12:00:10'));
    }

    public function test_perintah_artisan_mengirim_pengingat_dan_aman_diulang(): void
    {
        $event = $this->makeEvent($this->owner, ['starts_at' => now()->addMinutes(5)->setTimezone('Asia/Jakarta')->format('Y-m-d\TH:i'), 'ends_at' => null]);
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 10);

        $this->artisan('planning:dispatch-reminders')->expectsOutputToContain('Pengingat terkirim: 1')->assertSuccessful();
        $this->artisan('planning:dispatch-reminders')->expectsOutputToContain('Pengingat terkirim: 0')->assertSuccessful();
        $this->assertSame(1, AppNotification::query()->where('type', 'planning.reminder')->count());
    }

    public function test_perintah_terdaftar_pada_scheduler_tiap_menit(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'planning:dispatch-reminders'));

        $this->assertCount(1, $events);
        $this->assertSame('* * * * *', $events->first()->expression);
    }

    public function test_tugas_terlambat_diberitahukan_sekali(): void
    {
        $task = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Bayar PBB', 'starts_at' => '2026-12-10T10:00', 'ends_at' => null]);

        $this->assertSame(1, $this->dispatch('2026-12-10 04:00:00'));
        $this->assertSame(0, $this->dispatch('2026-12-10 05:00:00'));
        $this->assertDatabaseHas('notifications', ['type' => 'planning.task_overdue', 'user_id' => $this->owner->id]);

        $done = $this->makeEvent($this->owner, ['kind' => 'task', 'title' => 'Selesai', 'starts_at' => '2026-12-10T10:00', 'ends_at' => null]);
        $done->update(['status' => 'completed']);
        $this->assertSame(0, $this->dispatch('2026-12-11 04:00:00'));
        $this->assertSame($task->id, AppNotification::query()->where('type', 'planning.task_overdue')->first()->data['event_id']);
    }

    public function test_pengguna_hanya_dapat_menghapus_pengingat_miliknya(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);
        $reminder = app(ReminderService::class)->addToEvent($this->owner->id, $event, 15);

        $this->actingAs($member)->delete("/calendar/reminders/{$reminder->id}")->assertNotFound();
        $this->assertSame(1, Reminder::query()->count());

        $this->actingAs($this->owner)->delete("/calendar/reminders/{$reminder->id}")->assertRedirect();
        $this->assertSame(0, Reminder::query()->count());
    }

    public function test_pengingat_ganda_dan_offset_berlebihan_ditolak(): void
    {
        $event = $this->makeEvent($this->owner);
        $svc = app(ReminderService::class);
        $svc->addToEvent($this->owner->id, $event, 15);

        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/reminders", ['offset_minutes' => 15, 'channel' => 'in_app'])->assertSessionHasErrors('offset_minutes');
        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/reminders", ['offset_minutes' => 99999, 'channel' => 'in_app'])->assertSessionHasErrors('offset_minutes');
        $this->assertSame(1, Reminder::query()->count());
    }

    public function test_email_hanya_diantrekan_bila_pengguna_mengaktifkannya(): void
    {
        Mail::fake();
        $notifier = app(Notifier::class);

        $notifier->notify($this->owner->id, 'x.test', 'Tanpa email', 'isi', [], $this->household->id);
        Mail::assertNothingQueued();

        $this->actingAs($this->owner)->put('/notifications/preferences', ['email_enabled' => 1])->assertRedirect();
        $notifier->notify($this->owner->id, 'x.test', 'Dengan email', 'isi', [], $this->household->id, '/calendar');

        Mail::assertQueued(NotificationMail::class, fn (NotificationMail $m) => $m->hasTo($this->owner->email) && $m->subjectLine === 'Dengan email' && str_ends_with((string) $m->link, '/calendar'));
        $this->assertSame(2, AppNotification::query()->count(), 'notifikasi dalam aplikasi tetap tersimpan');
    }
}
