<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Data\ActivityExpense;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Contracts\ActivityDirectory;
use App\Modules\Media\Infrastructure\ActivityReportProvider;
use App\Modules\Media\Infrastructure\MediaSearchProvider;
use App\Modules\Media\Models\ActivityPlace;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaExternalLink;
use App\Modules\Planning\Application\EventService;
use App\Modules\Reporting\Contracts\LiveStreamGateway;
use App\Shared\Domain\DataClassification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Media\Fakes\FakeExpenseReader;
use Tests\Feature\Media\Fakes\FakeLiveStreamGateway;
use Tests\Support\World;

final class ActivityTest extends MediaTestCase
{
    /** @param  array<string, mixed>  $extra */
    private function activity(?User $by = null, array $extra = [], array $participants = []): ActivityRecord
    {
        $by ??= $this->owner;

        return app(ActivityService::class)->create($by->id, $this->household->id, $extra + ['title' => 'Liburan Bali', 'kind' => 'vacation', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27'], $participants);
    }

    public function test_membuat_aktivitas_dengan_peserta_pembuat_otomatis_ikut_dan_diaudit(): void
    {
        $rani = $this->actingMember('member', 'Rani');

        $this->actingAs($this->owner)->post('/activities', [
            'title' => 'Liburan Bali', 'kind' => 'vacation', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27', 'status' => 'planned',
            'description' => 'Pantai', 'participants' => [World::personId($rani)],
        ])->assertRedirect();

        $a = ActivityRecord::query()->firstOrFail();
        $this->assertEqualsCanonicalizing([World::personId($rani), World::personId($this->owner)], DB::table('activity_participants')->where('activity_id', $a->id)->pluck('person_id')->all());
        $this->assertDatabaseHas('audit_logs', ['action' => 'activity.created', 'subject_id' => $a->id]);
        $this->actingAs($this->owner)->get('/activities')->assertOk()->assertSee('Liburan Bali');
        $this->actingAs($this->owner)->get("/activities/{$a->id}")->assertOk()->assertSee('Rani');
    }

    public function test_validasi_aktivitas(): void
    {
        $base = ['title' => 'X', 'kind' => 'vacation', 'starts_on' => '2026-12-20', 'status' => 'planned'];

        $this->actingAs($this->owner)->post('/activities', ['title' => ''] + $base)->assertSessionHasErrors('title');
        $this->actingAs($this->owner)->post('/activities', ['kind' => 'rahasia'] + $base)->assertSessionHasErrors('kind');
        $this->actingAs($this->owner)->post('/activities', ['ends_on' => '2026-12-01'] + $base)->assertSessionHasErrors('ends_on');
        $this->actingAs($this->owner)->post('/activities', ['starts_on' => '20-12-2026'] + $base)->assertSessionHasErrors('starts_on');
        $this->assertSame(0, ActivityRecord::query()->count());
    }

    public function test_peserta_dari_luar_rumah_tangga_ditolak(): void
    {
        $stranger = World::user('Asing');
        World::household($stranger);

        $this->actingAs($this->owner)->post('/activities', ['title' => 'X', 'kind' => 'event', 'starts_on' => '2026-12-20', 'status' => 'planned', 'participants' => [World::personId($stranger)]])
            ->assertSessionHasErrors('participants');
        $this->assertSame(0, ActivityRecord::query()->count());
    }

    public function test_idor_aktivitas_rumah_tangga_lain(): void
    {
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreign = app(ActivityService::class)->create($stranger->id, $other->id, ['title' => 'Rahasia Asing', 'starts_on' => '2026-12-01']);

        $this->actingAs($this->owner)->get("/activities/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->owner)->get("/activities/{$foreign->id}/edit")->assertNotFound();
        $this->actingAs($this->owner)->put("/activities/{$foreign->id}", ['title' => 'Diretas', 'kind' => 'event', 'starts_on' => '2026-12-01', 'status' => 'planned'])->assertNotFound();
        $this->actingAs($this->owner)->delete("/activities/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->owner)->get("/activities/{$foreign->id}/report")->assertNotFound();
        $this->actingAs($this->owner)->get("/activities/{$foreign->id}/report.pdf")->assertNotFound();
        $this->actingAs($this->owner)->post("/activities/{$foreign->id}/places", ['name' => 'X'])->assertNotFound();
        $this->actingAs($this->owner)->get('/activities')->assertDontSee('Rahasia Asing');

        $this->assertSame('Rahasia Asing', $foreign->refresh()->title);
        $this->assertNull(app(ActivityDirectory::class)->find($this->owner->id, $this->household->id, $foreign->id));
    }

    public function test_anak_hanya_melihat_aktivitas_yang_diikuti_dan_tidak_dapat_membuat(): void
    {
        $child = $this->actingMember('child', 'Anak');
        $joined = $this->activity(extra: ['title' => 'Les Renang'], participants: [World::personId($child)]);
        $other = $this->activity(extra: ['title' => 'Rapat Dewasa']);

        $this->actingAs($child)->get('/activities')->assertSee('Les Renang')->assertDontSee('Rapat Dewasa');
        $this->actingAs($child)->get("/activities/{$joined->id}")->assertOk();
        $this->actingAs($child)->get("/activities/{$other->id}")->assertNotFound();
        $this->actingAs($child)->get("/activities/{$other->id}/report")->assertNotFound();
        $this->actingAs($child)->post('/activities', ['title' => 'X', 'kind' => 'event', 'starts_on' => '2026-12-20', 'status' => 'planned'])->assertForbidden();
        $this->actingAs($child)->put("/activities/{$joined->id}", ['title' => 'Ubah', 'kind' => 'event', 'starts_on' => '2026-12-20', 'status' => 'planned'])->assertForbidden();
    }

    public function test_hak_hapus_hanya_pembuat_atau_owner_admin(): void
    {
        $rani = $this->actingMember('member', 'Rani');
        $dedi = $this->actingMember('member', 'Dedi');
        $a = $this->activity($rani, ['title' => 'Acara Rani']);

        $this->actingAs($dedi)->delete("/activities/{$a->id}")->assertForbidden();
        $this->assertSame(1, ActivityRecord::query()->count());
        $this->actingAs($rani)->delete("/activities/{$a->id}")->assertRedirect(route('activities.index'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'activity.deleted', 'subject_id' => $a->id]);
    }

    public function test_menautkan_acara_kalender_dua_arah_dan_menolak_acara_asing(): void
    {
        $event = app(EventService::class)->create($this->owner->id, $this->household->id, ['kind' => 'event', 'title' => 'Liburan Bali', 'starts_at' => '2026-12-20T08:00', 'timezone' => 'Asia/Jakarta']);
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreignEvent = app(EventService::class)->create($stranger->id, $other->id, ['kind' => 'event', 'title' => 'Acara Asing', 'starts_at' => '2026-12-20T08:00', 'timezone' => 'Asia/Jakarta']);
        $a = $this->activity();

        $this->actingAs($this->owner)->put("/activities/{$a->id}/event", ['event_id' => $event->id])->assertRedirect();
        $this->assertSame($event->id, $a->refresh()->event_id);
        $this->assertSame($a->id, DB::table('events')->where('id', $event->id)->value('activity_id'));

        $this->actingAs($this->owner)->put("/activities/{$a->id}/event", ['event_id' => $foreignEvent->id])->assertSessionHasErrors('event_id');
        $this->assertSame($event->id, $a->refresh()->event_id);

        $this->actingAs($this->owner)->get("/activities/{$a->id}")->assertSee('Liburan Bali');

        $this->actingAs($this->owner)->put("/activities/{$a->id}/event", ['event_id' => ''])->assertRedirect();
        $this->assertNull(DB::table('events')->where('id', $event->id)->value('activity_id'));
    }

    public function test_menghapus_aktivitas_melepas_media_dan_tautan_acara_tanpa_menghapus_media(): void
    {
        $event = app(EventService::class)->create($this->owner->id, $this->household->id, ['kind' => 'event', 'title' => 'Acara', 'starts_at' => '2026-12-20T08:00', 'timezone' => 'Asia/Jakarta']);
        $a = $this->activity();
        app(ActivityService::class)->linkEvent($this->owner->id, $a, $event->id);
        $photo = $this->store($this->owner, 'a.jpg', $this->jpeg(), activityId: $a->id);

        $this->actingAs($this->owner)->delete("/activities/{$a->id}")->assertRedirect();

        $this->assertSame(1, MediaAsset::query()->count());
        $this->assertNull($photo->refresh()->activity_id);
        $this->assertNull(DB::table('events')->where('id', $event->id)->value('activity_id'));
    }

    public function test_menautkan_dan_melepas_media_hanya_yang_boleh_dikelola_pengguna(): void
    {
        $rani = $this->actingMember('member', 'Rani');
        $dedi = $this->actingMember('member', 'Dedi');
        $a = $this->activity();
        $mine = $this->photo($this->owner);
        $ranis = $this->photo($rani);
        $secret = $this->photo($rani, DataClassification::Private);

        $this->actingAs($this->owner)->post("/activities/{$a->id}/media", ['asset_id' => $mine->id])->assertRedirect();
        $this->assertSame($a->id, $mine->refresh()->activity_id);

        // owner rumah tangga berhak mengelola media bersama milik anggota, tetapi tidak media privat.
        $this->actingAs($this->owner)->post("/activities/{$a->id}/media", ['asset_id' => $ranis->id])->assertRedirect();
        $this->actingAs($this->owner)->post("/activities/{$a->id}/media", ['asset_id' => $secret->id])->assertForbidden();
        $this->assertNull($secret->refresh()->activity_id);

        // anggota biasa tidak boleh menautkan media milik orang lain.
        $other = $this->photo($rani);
        $this->actingAs($dedi)->post("/activities/{$a->id}/media", ['asset_id' => $other->id])->assertForbidden();
        $this->assertNull($other->refresh()->activity_id);

        $this->actingAs($this->owner)->delete("/activities/{$a->id}/media/{$mine->id}")->assertRedirect();
        $this->assertNull($mine->refresh()->activity_id);
        $this->actingAs($this->owner)->delete("/activities/{$a->id}/media/{$mine->id}")->assertForbidden();
        $this->assertDatabaseHas('audit_logs', ['action' => 'activity.media_attached', 'subject_id' => $a->id]);
    }

    public function test_tempat_ditambah_divalidasi_dan_dihapus(): void
    {
        $a = $this->activity();

        $this->actingAs($this->owner)->post("/activities/{$a->id}/places", ['name' => 'Pantai Kuta', 'lat' => '-8.7184', 'lng' => '115.1686'])->assertRedirect();
        $this->actingAs($this->owner)->post("/activities/{$a->id}/places", ['name' => 'Ubud'])->assertRedirect();
        $this->actingAs($this->owner)->post("/activities/{$a->id}/places", ['name' => 'Salah', 'lat' => '95', 'lng' => '10'])->assertSessionHasErrors('lat');
        $this->actingAs($this->owner)->post("/activities/{$a->id}/places", ['name' => 'Salah', 'lat' => '10', 'lng' => '190'])->assertSessionHasErrors('lng');
        $this->actingAs($this->owner)->post("/activities/{$a->id}/places", ['name' => '', 'lat' => '1'])->assertSessionHasErrors('name');
        $this->assertSame(2, ActivityPlace::query()->count());

        $place = ActivityPlace::query()->where('name', 'Ubud')->firstOrFail();
        $this->actingAs($this->owner)->delete("/activities/{$a->id}/places/{$place->id}")->assertRedirect();
        $this->assertSame(1, ActivityPlace::query()->count());
    }

    // ---- laporan akhir (PRD §14.2) ----

    public function test_laporan_aktivitas_menggabungkan_peserta_pengeluaran_media_tempat_dan_linimasa(): void
    {
        $reader = new FakeExpenseReader;
        $this->app->instance(ActivityExpenseReader::class, $reader);
        $rani = $this->actingMember('member', 'Rani');
        $a = $this->activity(participants: [World::personId($rani)]);
        $reader->byActivity[$a->id] = [
            new ActivityExpense('t1', '2026-12-20', 'Tiket pesawat', '2500000.0000', 'IDR', 'Kas'),
            new ActivityExpense('t2', '2026-12-21', 'Hotel', '1750000.5000', 'IDR', 'Bank'),
            new ActivityExpense('t3', '2026-12-22', 'Souvenir', '12.5000', 'USD', null),
        ];
        $this->store($this->owner, 'pantai.jpg', $this->jpeg(), activityId: $a->id);
        $this->store($this->owner, 'klip.mp4', $this->mp4(), activityId: $a->id);
        app(ActivityService::class)->addPlace($this->owner->id, $a, 'Pantai Kuta', '-8.7184', '115.1686');

        $html = $this->actingAs($this->owner)->get("/activities/{$a->id}/report")->assertOk();
        $html->assertSee('Liburan Bali')->assertSee('Rani')->assertSee('Pemilik Rumah')
            ->assertSee('Tiket pesawat')->assertSee('Hotel')
            ->assertSee('Rp 4.250.001')                 // 2.500.000 + 1.750.000,5 dibulatkan tampilan IDR
            ->assertSee('USD 12,50')
            ->assertSee('pantai.jpg')->assertSee('klip.mp4')->assertSee('Foto: 1')->assertSee('Video: 1')
            ->assertSee('Pantai Kuta')->assertSee('Linimasa')->assertSee('Pengeluaran: Hotel', false);
        $this->assertDatabaseHas('audit_logs', ['action' => 'activity.report_generated', 'subject_id' => $a->id]);
    }

    public function test_laporan_tanpa_integrasi_pengeluaran_menampilkan_belum_aktif(): void
    {
        unset($this->app[ActivityExpenseReader::class]);
        $a = $this->activity();

        $this->actingAs($this->owner)->get("/activities/{$a->id}/report")->assertOk()->assertSee('Integrasi pengeluaran belum aktif');
        $this->actingAs($this->owner)->get("/activities/{$a->id}")->assertOk()->assertSee('Integrasi pengeluaran belum aktif');
    }

    public function test_laporan_tidak_membocorkan_media_privat_milik_orang_lain(): void
    {
        $this->app->instance(ActivityExpenseReader::class, new FakeExpenseReader);
        $rani = $this->actingMember('member', 'Rani');
        $a = $this->activity(participants: [World::personId($rani)]);
        $this->store($rani, 'rahasia-rani.jpg', $this->jpeg(), DataClassification::Private, activityId: $a->id);
        $this->store($this->owner, 'umum.jpg', $this->jpeg(), activityId: $a->id);

        $ownerReport = $this->actingAs($this->owner)->get("/activities/{$a->id}/report")->assertOk();
        $ownerReport->assertSee('umum.jpg')->assertDontSee('rahasia-rani.jpg')->assertSee('1 media lain bersifat privat');
        $this->actingAs($rani)->get("/activities/{$a->id}/report")->assertSee('rahasia-rani.jpg');
    }

    public function test_laporan_pdf_dihasilkan(): void
    {
        $this->app->instance(ActivityExpenseReader::class, new FakeExpenseReader);
        $a = $this->activity();

        $response = $this->actingAs($this->owner)->get("/activities/{$a->id}/report.pdf")->assertOk();

        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('%PDF', (string) $response->getContent());
        $this->assertStringContainsString('laporan-aktivitas-liburan-bali.pdf', (string) $response->headers->get('Content-Disposition'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'activity.report_generated', 'subject_id' => $a->id]);
    }

    // ---- siaran langsung ----

    public function test_siaran_langsung_membuat_tautan_menyimpan_watch_url_tetapi_bukan_kunci_stream(): void
    {
        $gateway = new FakeLiveStreamGateway;
        $this->app->instance(LiveStreamGateway::class, $gateway);
        $a = $this->activity();

        $response = $this->actingAs($this->owner)->post("/activities/{$a->id}/live", ['title' => 'Siaran Keluarga', 'privacy' => 'unlisted'])->assertRedirect();
        $response->assertSessionHas('live_ingest');

        $link = MediaExternalLink::query()->firstOrFail();
        $this->assertSame(['youtube_live', 'live', 'unlisted', 'https://youtube.com/watch?v=live-1'], [$link->provider, $link->status, $link->privacy, $link->url]);
        $this->assertStringNotContainsString('KUNCI-RAHASIA', json_encode(DB::table('media_external_links')->get(), JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.live_started', 'subject_id' => $a->id]);

        // Kunci stream ditampilkan satu kali (flash) kepada pembuat siaran, lalu tidak pernah lagi.
        $first = $this->actingAs($this->owner)->get("/activities/{$a->id}")->assertOk();
        $first->assertSee('https://youtube.com/watch?v=live-1', false)->assertSee('KUNCI-RAHASIA-STREAM');
        $second = $this->actingAs($this->owner)->get("/activities/{$a->id}")->assertOk();
        $second->assertSee('https://youtube.com/watch?v=live-1', false)->assertDontSee('KUNCI-RAHASIA-STREAM');

        $this->actingAs($this->owner)->post("/activities/{$a->id}/live/{$link->id}/end")->assertRedirect();
        $this->assertSame('ended', $link->refresh()->status);
        $this->assertSame(['live-1'], $gateway->ended);
    }

    public function test_siaran_langsung_tanpa_integrasi_atau_gagal_ditangani_ramah(): void
    {
        unset($this->app[LiveStreamGateway::class]);
        $a = $this->activity();
        $this->actingAs($this->owner)->post("/activities/{$a->id}/live", ['title' => 'S', 'privacy' => 'private'])->assertSessionHasErrors('live');

        $gateway = new FakeLiveStreamGateway;
        $gateway->fails = true;
        $this->app->instance(LiveStreamGateway::class, $gateway);
        $response = $this->actingAs($this->owner)->post("/activities/{$a->id}/live", ['title' => 'S', 'privacy' => 'private']);
        $response->assertSessionHasErrors('live');
        $this->assertStringNotContainsString('rahasia-xyz', json_encode(session('errors')->getBag('default')->all(), JSON_THROW_ON_ERROR));
        $this->assertSame(0, MediaExternalLink::query()->count());

        $this->actingAs($this->owner)->post("/activities/{$a->id}/live", ['title' => 'S', 'privacy' => 'publik'])->assertSessionHasErrors('privacy');
    }

    public function test_pencarian_aktivitas_dan_ekspor_dan_direktori(): void
    {
        $child = $this->actingMember('child', 'Anak');
        $a = $this->activity(extra: ['title' => 'Pesta Ulang Tahun Nenek']);

        $search = app(MediaSearchProvider::class);
        $this->assertSame(['Pesta Ulang Tahun Nenek'], array_map(fn ($r) => $r->title, $search->search($this->owner->id, $this->household->id, 'nenek')));
        $this->assertSame([], $search->search($child->id, $this->household->id, 'nenek'), 'anak tidak ikut serta');

        $dir = app(ActivityDirectory::class);
        $this->assertSame([$a->id], array_map(fn ($v) => $v->id, $dir->forHousehold($this->owner->id, $this->household->id)));
        $this->assertSame([], $dir->forHousehold($child->id, $this->household->id));

        $reports = (new ActivityReportProvider)->reports();
        $this->assertSame('activities.view', $reports[0]->permission);
        $this->assertTrue(Route::has($reports[0]->routeName));
    }
}
