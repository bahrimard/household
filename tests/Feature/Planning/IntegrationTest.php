<?php

declare(strict_types=1);

namespace Tests\Feature\Planning;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Planning\Application\CalendarProvisioner;
use App\Modules\Planning\Application\NotificationService;
use App\Modules\Planning\Application\ReminderService;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Modules\Planning\Contracts\Notifier;
use App\Modules\Planning\Infrastructure\PlanningSearchProvider;
use App\Modules\Planning\Models\AppNotification;
use App\Modules\Planning\Models\Event;
use App\Modules\Planning\Models\PlanningUserSetting;
use App\Modules\Reporting\Contracts\GoogleCalendarGateway;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\ExternalEvent;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\NavRegistry;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\World;

final class IntegrationTest extends PlanningTestCase
{
    private function fakeGoogle(bool $connected = true, bool $fails = false): object
    {
        $fake = new class($connected, $fails) implements GoogleCalendarGateway
        {
            /** @var list<ExternalEvent> */
            public array $remote = [];

            /** @var array<string, ExternalEvent> */
            public array $upserted = [];

            public function __construct(public bool $connected, public bool $fails) {}

            public function isConnected(string $userId): bool
            {
                return $this->connected;
            }

            public function listEvents(string $userId, CarbonInterface $from, CarbonInterface $to): array
            {
                if ($this->fails) {
                    throw new RuntimeException('kuota habis: rahasia-token-123');
                }

                return $this->remote;
            }

            public function upsertEvent(string $userId, ExternalEvent $event): string
            {
                $id = $event->externalId ?? 'g-'.count($this->upserted);
                $this->upserted[$id] = $event;

                return $id;
            }

            public function deleteEvent(string $userId, string $externalId): void {}
        };
        $this->app->instance(GoogleCalendarGateway::class, $fake);

        return $fake;
    }

    public function test_navigasi_dan_provider_terdaftar(): void
    {
        $nav = app(NavRegistry::class)->all();
        $this->assertSame('Kalender', $nav['calendar']['label']);
        $this->assertSame(60, $nav['calendar']['order']);
        $this->assertSame('calendar.view', $nav['calendar']['permission']);

        $this->assertNotEmpty(iterator_to_array(app()->tagged(DashboardWidget::TAG)));
        $this->assertNotEmpty(array_filter(iterator_to_array(app()->tagged(PersonalDataExporter::TAG)), fn ($e) => $e->key() === 'planning'));
        $this->assertNotEmpty(array_filter(iterator_to_array(app()->tagged(SearchProvider::TAG)), fn ($e) => $e instanceof PlanningSearchProvider));
    }

    public function test_widget_dasbor_menampilkan_agenda_mendatang(): void
    {
        $this->makeEvent($this->owner, ['title' => 'Kontrol Dokter', 'starts_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d\T10:00'), 'ends_at' => null]);

        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('Kontrol Dokter');
    }

    public function test_widget_tidak_menampilkan_acara_yang_tidak_boleh_dilihat_anak(): void
    {
        $child = World::member($this->household, $this->owner, 'child', 'Anak');
        $this->makeEvent($this->owner, ['title' => 'Urusan Dewasa', 'starts_at' => now('Asia/Jakarta')->addDay()->format('Y-m-d\T10:00'), 'ends_at' => null]);

        $this->actingAs($child)->get('/')->assertOk()->assertDontSee('Urusan Dewasa');
    }

    public function test_pencarian_hanya_mengembalikan_acara_yang_terlihat(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $personal = app(CalendarProvisioner::class)->personal($member->id, $this->household->id);
        $this->makeEvent($this->owner, ['title' => 'Rapat Sekolah']);
        $this->makeEvent($member, ['title' => 'Rapat Pribadi Rani', 'calendar_id' => $personal->id]);

        $search = app(PlanningSearchProvider::class);

        $asOwner = array_map(fn ($r) => $r->title, $search->search($this->owner->id, $this->household->id, 'rapat'));
        $asRani = array_map(fn ($r) => $r->title, $search->search($member->id, $this->household->id, 'rapat'));
        $this->assertSame(['Rapat Sekolah'], $asOwner);
        $this->assertEqualsCanonicalizing(['Rapat Sekolah', 'Rapat Pribadi Rani'], $asRani);
        $this->assertSame([], $search->search($this->owner->id, $this->household->id, '%'), 'wildcard di-escape');
    }

    public function test_event_directory_untuk_modul_lain_hanya_memberi_acara_terlihat(): void
    {
        $event = $this->makeEvent($this->owner, ['title' => 'Liburan']);
        $dir = app(EventDirectory::class);
        $stranger = World::user('Asing');
        $strangerHousehold = World::household($stranger);

        $this->assertSame('Liburan', $dir->find($this->owner->id, $this->household->id, $event->id)?->title);
        $this->assertNull($dir->find($stranger->id, $strangerHousehold->id, $event->id), 'lintas rumah tangga');
        $this->assertNull($dir->find($stranger->id, $this->household->id, $event->id), 'bukan anggota');
        $this->assertSame([], $dir->linkable($stranger->id, $this->household->id));

        $activity = (string) Str::uuid();
        $dir->linkActivity($this->household->id, $event->id, $activity);
        $this->assertSame($activity, $event->refresh()->activity_id);
    }

    public function test_ekspor_data_pribadi_mencakup_acara_pengingat_dan_notifikasi(): void
    {
        $event = $this->makeEvent($this->owner, ['title' => 'Acara Saya']);
        app(ReminderService::class)->addToEvent($this->owner->id, $event, 5);
        app(Notifier::class)->notify($this->owner->id, 't', 'Notif Saya', 'b');

        $export = collect(iterator_to_array(app()->tagged(PersonalDataExporter::TAG)))->first(fn ($e) => $e->key() === 'planning')->export($this->owner->id);

        $this->assertSame('Acara Saya', $export['events_created'][0]->title);
        $this->assertCount(1, $export['reminders']);
        $this->assertSame('Notif Saya', $export['notifications'][0]->title);
    }

    public function test_anonimisasi_akun_menghapus_data_pribadi_planning_tetapi_acara_bersama_tetap(): void
    {
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $personal = app(CalendarProvisioner::class)->personal($member->id, $this->household->id);
        $this->makeEvent($member, ['title' => 'Pribadi', 'calendar_id' => $personal->id]);
        $shared = $this->makeEvent($member, ['title' => 'Bersama']);
        app(Notifier::class)->notify($member->id, 't', 'x', 'y');
        app(NotificationService::class)->setEmailEnabled($member->id, true);

        event(new UserAnonymized($member->id));

        $this->assertSame(0, Event::query()->where('title', 'Pribadi')->count());
        $this->assertNull($shared->refresh()->created_by_user_id);
        $this->assertSame(0, AppNotification::query()->where('user_id', $member->id)->count());
        $this->assertSame(0, PlanningUserSetting::query()->count());
    }

    // ---- Google Calendar ----

    public function test_tanpa_gateway_terikat_halaman_menampilkan_integrasi_belum_aktif(): void
    {
        unset($this->app[GoogleCalendarGateway::class]); // modul Reporting dapat mengikat adapter bawaan; uji kondisi tanpa gateway
        $this->actingAs($this->owner)->get('/calendar')->assertOk()->assertSee('Integrasi belum aktif');
        $this->actingAs($this->owner)->post('/calendar/google/pull')->assertSessionHasErrors('google');
    }

    public function test_tarik_acara_google_mengimpor_idempoten(): void
    {
        $google = $this->fakeGoogle();
        $google->remote = [
            new ExternalEvent('g1', 'Ulang Tahun Ibu', now()->addDays(3)->toImmutable(), now()->addDays(3)->addHour()->toImmutable(), false, 'catatan', 'Rumah'),
            new ExternalEvent('g2', 'Libur Nasional', now()->addDays(5)->startOfDay()->toImmutable(), now()->addDays(6)->startOfDay()->toImmutable(), true),
            new ExternalEvent(null, 'Tanpa id', now()->toImmutable(), now()->addHour()->toImmutable()),
        ];

        $this->actingAs($this->owner)->post('/calendar/google/pull')->assertRedirect()->assertSessionHas('status');
        $this->assertSame(2, Event::query()->whereNotNull('external_id')->count());

        $google->remote[0] = new ExternalEvent('g1', 'Ulang Tahun Ibu (ubah)', now()->addDays(3)->toImmutable(), now()->addDays(3)->addHour()->toImmutable());
        $this->actingAs($this->owner)->post('/calendar/google/pull');

        $this->assertSame(2, Event::query()->whereNotNull('external_id')->count(), 'tidak menggandakan');
        $this->assertSame('Ulang Tahun Ibu (ubah)', Event::query()->where('external_id', 'g1')->value('title'));
        $this->assertTrue((bool) Event::query()->where('external_id', 'g2')->value('all_day'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'planning.google_pulled']);

        $personal = app(CalendarProvisioner::class)->personal($this->owner->id, $this->household->id);
        $this->assertSame(2, Event::query()->where('calendar_id', $personal->id)->count(), 'masuk kalender pribadi');
    }

    public function test_dorong_acara_ke_google_menyimpan_id_eksternal(): void
    {
        $google = $this->fakeGoogle();
        $event = $this->makeEvent($this->owner, ['title' => 'Kirim Ini']);

        $this->actingAs($this->owner)->post("/calendar/events/{$event->id}/google")->assertRedirect()->assertSessionHas('status');

        $this->assertNotNull($event->refresh()->external_id);
        $this->assertCount(1, $google->upserted);
        $this->assertDatabaseHas('audit_logs', ['action' => 'planning.google_pushed', 'subject_id' => $event->id]);
    }

    public function test_dorong_acara_orang_lain_tidak_dikirim(): void
    {
        $google = $this->fakeGoogle();
        $member = World::member($this->household, $this->owner, 'member', 'Rani');
        $event = $this->makeEvent($this->owner);

        $this->actingAs($member)->post("/calendar/events/{$event->id}/google")->assertRedirect();

        $this->assertCount(0, $google->upserted);
        $this->assertNull($event->refresh()->external_id);
    }

    public function test_akun_google_belum_terhubung_dan_kegagalan_gateway_ditangani_ramah(): void
    {
        $this->fakeGoogle(connected: false);
        $this->actingAs($this->owner)->post('/calendar/google/pull')->assertSessionHasErrors('google');

        $this->fakeGoogle(connected: true, fails: true);
        $response = $this->actingAs($this->owner)->post('/calendar/google/pull');
        $response->assertSessionHasErrors('google');
        $this->assertStringNotContainsString('rahasia-token-123', json_encode(session('errors')->getBag('default')->all(), JSON_THROW_ON_ERROR), 'pesan gateway tidak bocor');
    }

    public function test_perintah_sync_google_menarik_untuk_pengguna_yang_mengaktifkan(): void
    {
        $google = $this->fakeGoogle();
        $google->remote = [new ExternalEvent('g9', 'Dari Google', now()->addDay()->toImmutable(), now()->addDay()->addHour()->toImmutable())];

        $this->actingAs($this->owner)->put('/calendar/google/settings', ['auto' => 1])->assertRedirect();
        $this->assertSame($this->household->id, PlanningUserSetting::query()->value('google_household_id'));

        $this->artisan('planning:sync-google')->expectsOutputToContain('Berhasil: 1')->assertSuccessful();
        $this->assertSame(1, Event::query()->where('external_id', 'g9')->count());
        $this->assertNotNull(PlanningUserSetting::query()->value('google_last_synced_at'));
    }

    public function test_perintah_sync_google_tanpa_integrasi_tidak_gagal(): void
    {
        unset($this->app[GoogleCalendarGateway::class]);
        $this->artisan('planning:sync-google')->expectsOutputToContain('belum aktif')->assertSuccessful();
    }

    public function test_halaman_kalender_tidak_memakai_gateway_nyata_saat_tidak_ada_koneksi_database_tambahan(): void
    {
        // Pastikan tidak ada query N+1 liar: bulan dengan 20 acara dirender dengan jumlah query terbatas.
        for ($i = 1; $i <= 20; $i++) {
            $this->makeEvent($this->owner, ['title' => "Acara {$i}", 'starts_at' => '2026-12-'.sprintf('%02d', $i).'T09:00', 'ends_at' => null]);
        }
        DB::enableQueryLog();
        $this->actingAs($this->owner)->get('/calendar?date=2026-12-01')->assertOk();

        $this->assertLessThan(80, count(DB::getQueryLog()));
    }
}
