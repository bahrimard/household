<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Data\ActivityExpense;
use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\MediaDisk;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\StorageProvider;
use App\Modules\Planning\Application\EventService;
use App\Modules\Reporting\Contracts\YouTubeGateway;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Media\Fakes\FakeExpenseReader;
use Tests\Feature\Media\Fakes\FakeYouTubeGateway;
use Tests\Support\World;

final class StorageAndScenarioTest extends MediaTestCase
{
    /** @return array<string, mixed> */
    private function s3(array $override = []): array
    {
        return $override + ['name' => 'R2 Keluarga', 'kind' => 's3', 'key' => 'AKIA-KUNCI-123', 'secret' => 'RAHASIA-SANGAT-PANJANG', 'bucket' => 'arsip', 'region' => 'auto', 'endpoint' => 'https://acct.r2.cloudflarestorage.com'];
    }

    public function test_hanya_owner_dan_admin_mengelola_penyimpanan(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $admin = $this->actingMember('admin', 'Admin');

        $this->actingAs($member)->get('/gallery/storage')->assertForbidden();
        $this->actingAs($member)->post('/gallery/storage', $this->s3())->assertForbidden();
        $this->actingAs($admin)->get('/gallery/storage')->assertOk();
        $this->actingAs($admin)->post('/gallery/storage', $this->s3())->assertRedirect();
        $this->assertSame(1, StorageProvider::query()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.storage_provider_created']);
    }

    public function test_konfigurasi_penyimpanan_terenkripsi_dan_rahasia_tidak_pernah_ditampilkan(): void
    {
        $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['is_default' => 1]))->assertRedirect();

        $raw = (string) DB::table('storage_providers')->value('config');
        $this->assertStringNotContainsString('RAHASIA-SANGAT-PANJANG', $raw);
        $this->assertStringNotContainsString('AKIA-KUNCI-123', $raw);
        $this->assertSame('RAHASIA-SANGAT-PANJANG', StorageProvider::query()->firstOrFail()->config['secret']);
        $this->assertStringNotContainsString('RAHASIA-SANGAT-PANJANG', StorageProvider::query()->firstOrFail()->toJson());

        $page = $this->actingAs($this->owner)->get('/gallery/storage')->assertOk();
        $page->assertSee('R2 Keluarga')->assertDontSee('RAHASIA-SANGAT-PANJANG')->assertDontSee('AKIA-KUNCI-123');
    }

    public function test_endpoint_internal_atau_tidak_aman_ditolak(): void
    {
        foreach (['http://acct.example.com', 'https://localhost', 'https://127.0.0.1', 'https://10.0.0.5:9000', 'https://169.254.169.254', 'https://metadata.internal', 'ftp://x.example.com', 'https://user:pass@x.example.com'] as $endpoint) {
            $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['endpoint' => $endpoint]))->assertSessionHasErrors('endpoint');
        }
        $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['bucket' => '']))->assertSessionHasErrors('bucket');
        $this->assertSame(0, StorageProvider::query()->count());
    }

    public function test_hanya_satu_penyedia_bawaan_dan_penyedia_yang_dipakai_tidak_dapat_dihapus(): void
    {
        $this->photo($this->owner); // diunggah sebelum ada penyedia S3 (tes tidak boleh menghubungi jaringan)
        $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['name' => 'A', 'is_default' => 1]));
        $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['name' => 'B', 'is_default' => 1]));
        $a = StorageProvider::query()->where('name', 'A')->firstOrFail();
        $b = StorageProvider::query()->where('name', 'B')->firstOrFail();
        $this->assertSame([false, true], [$a->is_default, $b->is_default]);

        $this->actingAs($this->owner)->post("/gallery/storage/{$a->id}/default")->assertRedirect();
        $this->assertSame([true, false], [$a->refresh()->is_default, $b->refresh()->is_default]);

        $local = StorageProvider::query()->create(['household_id' => $this->household->id, 'name' => 'L', 'kind' => 'local', 'is_default' => false]);
        MediaAsset::query()->update(['storage_provider_id' => $local->id]);
        $this->actingAs($this->owner)->delete("/gallery/storage/{$local->id}")->assertSessionHasErrors('provider');
        $this->actingAs($this->owner)->delete("/gallery/storage/{$b->id}")->assertRedirect();
        $this->assertSame(2, StorageProvider::query()->count());
    }

    public function test_idor_penyedia_rumah_tangga_lain(): void
    {
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreign = StorageProvider::query()->create(['household_id' => $other->id, 'name' => 'Asing', 'kind' => 'local', 'is_default' => false]);

        $this->actingAs($this->owner)->delete("/gallery/storage/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->owner)->post("/gallery/storage/{$foreign->id}/default")->assertNotFound();
        $this->actingAs($this->owner)->get('/gallery/storage')->assertDontSee('Asing');
    }

    public function test_pemilih_disk_memakai_disk_media_penyedia_s3_default_dan_disk_tercatat_per_media(): void
    {
        $disks = app(MediaDisk::class);
        $this->assertSame('media_test', $disks->defaultName());

        [$disk, $name, $providerId] = $disks->forUpload($this->household->id);
        $this->assertInstanceOf(Filesystem::class, $disk);
        $this->assertSame(['media_test', null], [$name, $providerId]);

        // Media yang sudah tersimpan di disk lama tetap dibaca dari disk lamanya.
        $asset = $this->photo($this->owner);

        $this->actingAs($this->owner)->post('/gallery/storage', $this->s3(['is_default' => 1]));
        $provider = StorageProvider::query()->firstOrFail();
        [$s3, $s3Name, $s3Id] = $disks->forUpload($this->household->id);
        $this->assertInstanceOf(Filesystem::class, $s3);
        $this->assertSame(['provider:'.$provider->id, $provider->id], [$s3Name, $s3Id]);
        $this->assertNotSame($disk, $s3);

        $this->assertSame($disks->forAsset($asset)->get($asset->path), \Storage::disk('media_test')->get($asset->path));
    }

    public function test_media_bisa_dilayani_dari_disk_lokal_selain_default_sesuai_catatan_disk(): void
    {
        $asset = $this->photo($this->owner);
        \Storage::fake('arsip_lama');
        \Storage::disk('arsip_lama')->put($asset->path, \Storage::disk('media_test')->get($asset->path));
        $asset->update(['disk' => 'arsip_lama']);
        \Storage::disk('media_test')->delete($asset->path);

        $this->actingAs($this->owner)->get("/gallery/{$asset->id}/download")->assertOk();
    }

    // ---- Skenario D (PRD §19.4): liburan keluarga, bagian Planning + Media ----

    public function test_skenario_d_liburan_keluarga_dari_acara_hingga_arsip_aktivitas(): void
    {
        $reader = new FakeExpenseReader;
        $this->app->instance(ActivityExpenseReader::class, $reader);
        $this->app->instance(YouTubeGateway::class, new FakeYouTubeGateway);

        $istri = $this->actingMember('member', 'Siti');
        $anak = $this->actingMember('child', 'Dina');

        // 1. Pengguna membuat acara liburan di kalender dan mengundang keluarga (peserta + notifikasi).
        $this->actingAs($this->owner)->post('/calendar/events', [
            'kind' => 'event', 'title' => 'Liburan Keluarga Bali', 'starts_at' => '2026-12-20T07:00', 'ends_at' => '2026-12-27T20:00', 'timezone' => 'Asia/Jakarta',
            'participants' => [World::personId($istri), World::personId($anak)], 'visible_to_children' => 1,
        ])->assertRedirect();
        $event = DB::table('events')->where('title', 'Liburan Keluarga Bali')->first();
        $this->assertNotNull($event);
        $this->assertDatabaseHas('notifications', ['user_id' => $istri->id, 'type' => 'planning.event_invited']);
        $this->actingAs($istri)->post("/calendar/events/{$event->id}/rsvp", ['rsvp' => 'accepted'])->assertRedirect();
        $this->actingAs($anak)->get("/calendar/events/{$event->id}")->assertOk()->assertSee('Liburan Keluarga Bali');

        // 2. Aktivitas dibuat dengan peserta dan ditautkan ke acara.
        $this->actingAs($this->owner)->post('/activities', [
            'title' => 'Liburan Keluarga Bali', 'kind' => 'vacation', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-27', 'status' => 'ongoing',
            'participants' => [World::personId($istri), World::personId($anak)],
        ])->assertRedirect();
        $activity = ActivityRecord::query()->firstOrFail();
        $this->actingAs($this->owner)->put("/activities/{$activity->id}/event", ['event_id' => $event->id])->assertRedirect();
        $this->assertSame($activity->id, DB::table('events')->where('id', $event->id)->value('activity_id'));

        // 3. Pengeluaran liburan tercatat (modul Accounting, di sini lewat kontrak pembaca) dan tertaut ke aktivitas.
        $reader->byActivity[$activity->id] = [
            new ActivityExpense('x1', '2026-12-20', 'Tiket pesawat 3 orang', '4500000.0000', 'IDR', 'Bank'),
            new ActivityExpense('x2', '2026-12-22', 'Penginapan', '3200000.0000', 'IDR', 'Kas'),
        ];

        // 4. Video diunggah (multi-berkas lewat web) ke aktivitas; foto privat Siti tidak ikut laporan orang lain.
        $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('pantai.mp4', $this->mp4()), $this->fake('sunset.jpg', $this->jpeg())], 'activity_id' => $activity->id])
            ->assertOk()->assertJsonCount(2, 'uploaded');
        $this->actingAs($istri)->postJson('/gallery', ['files' => [$this->fake('rahasia-siti.jpg', $this->jpeg())], 'activity_id' => $activity->id, 'classification' => 'private'])->assertOk();

        // 5. Tempat dilampirkan.
        $this->actingAs($this->owner)->post("/activities/{$activity->id}/places", ['name' => 'Pantai Sanur', 'lat' => '-8.6775', 'lng' => '115.2630'])->assertRedirect();

        // 6. Laporan akhir menggabungkan semuanya.
        $report = $this->actingAs($this->owner)->get("/activities/{$activity->id}/report")->assertOk();
        $report->assertSee('Liburan Keluarga Bali')->assertSee('Siti')->assertSee('Dina')
            ->assertSee('Tiket pesawat 3 orang')->assertSee('Rp 7.700.000')
            ->assertSee('pantai.mp4')->assertSee('sunset.jpg')->assertSee('Pantai Sanur')
            ->assertDontSee('rahasia-siti.jpg')->assertSee('1 media lain bersifat privat');
        $this->actingAs($this->owner)->get("/activities/{$activity->id}/report.pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        // Anak (peserta) melihat aktivitas dan media bersama dari aktivitas itu, namun bukan media privat.
        $this->actingAs($anak)->get("/activities/{$activity->id}")->assertOk()->assertSee('Liburan Keluarga Bali');
        $sunset = MediaAsset::query()->where('original_name', 'sunset.jpg')->firstOrFail();
        $secret = MediaAsset::query()->where('original_name', 'rahasia-siti.jpg')->firstOrFail();
        $this->actingAs($anak)->get("/gallery/{$sunset->id}/download")->assertOk();
        $this->actingAs($anak)->get("/gallery/{$secret->id}/download")->assertForbidden();

        // Setiap langkah tersensitif tercatat di audit.
        foreach (['planning.event_created', 'activity.created', 'activity.event_linked', 'media.uploaded', 'activity.report_generated'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'household_id' => $this->household->id]);
        }
        $this->assertTrue(app(ActivityService::class)->canView($anak->id, $this->household->id));
        $this->assertNotNull(app(EventService::class));
    }
}
