<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Identity\Models\User;
use App\Modules\Media\Application\YouTubeUploads;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaExternalLink;
use App\Modules\Media\Models\UploadJob;
use App\Modules\Reporting\Contracts\YouTubeGateway;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Tests\Feature\Media\Fakes\FakeYouTubeGateway;
use Tests\Support\World;

final class YouTubeTest extends MediaTestCase
{
    private FakeYouTubeGateway $gateway;

    protected function setUp(): void
    {
        parent::setUp();
        $this->gateway = new FakeYouTubeGateway;
        $this->app->instance(YouTubeGateway::class, $this->gateway);
    }

    private function video(?User $by = null, DataClassification $class = DataClassification::Shared): MediaAsset
    {
        return $this->store($by ?? $this->owner, 'liburan.mp4', $this->mp4(3000), $class);
    }

    /** @return array<string, mixed> */
    private function form(array $override = []): array
    {
        return $override + ['title' => 'Liburan Bali', 'description' => 'Seru', 'privacy' => 'unlisted', 'consent' => '1'];
    }

    public function test_unggah_sukses_menyimpan_tautan_status_job_audit_dan_notifikasi(): void
    {
        $asset = $this->video();

        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form())->assertRedirect()->assertSessionHas('status');

        $job = UploadJob::query()->firstOrFail();
        $this->assertSame(['done', 1, 3], [$job->status, $job->attempts, $job->max_attempts]);
        $this->assertNull($job->last_error);

        $link = MediaExternalLink::query()->firstOrFail();
        $this->assertSame([$asset->id, 'youtube', 'yt-1', 'https://youtu.be/yt-1', 'unlisted'], [$link->media_asset_id, $link->provider, $link->external_id, $link->url, $link->privacy]);
        $this->assertSame($link->id, $job->external_link_id);

        $this->assertCount(1, $this->gateway->uploads);
        $up = $this->gateway->uploads[0];
        $this->assertSame([$this->owner->id, 'Liburan Bali', 'Seru', 'unlisted'], [$up['user'], $up['title'], $up['description'], $up['privacy']]);
        $this->assertTrue($up['existed']);
        $this->assertSame($asset->size, $up['size'], 'isi berkas asli dikirim');
        $this->assertFileDoesNotExist($up['path'], 'salinan sementara dibersihkan');

        foreach (['media.upload_queued', 'media.youtube_uploaded'] as $action) {
            $this->assertDatabaseHas('audit_logs', ['action' => $action, 'household_id' => $this->household->id]);
        }
        $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->id, 'type' => 'media.youtube_uploaded']);
        MediaAsset::query()->findOrFail($asset->id); // berkas asli tetap di arsip
        \Storage::disk('media_test')->assertExists($asset->path);
    }

    public function test_kegagalan_dicoba_ulang_dengan_backoff_tercatat_lalu_berhasil(): void
    {
        $this->gateway->failTimes = 2;
        $asset = $this->video();
        $svc = app(YouTubeUploads::class);

        $job = $svc->enqueue($this->owner->id, $asset, 'Judul', '', 'private', true);   // percobaan 1 (sync): gagal, dijadwalkan ulang
        $job->refresh();
        $this->assertSame(['queued', 1], [$job->status, $job->attempts]);
        $this->assertStringContainsString('quotaExceeded', (string) $job->last_error);
        $this->assertNotNull($job->next_attempt_at);

        $this->assertSame(300, $svc->attempt($job->id), 'backoff percobaan ke-2');
        $job->refresh();
        $this->assertSame(['queued', 2], [$job->status, $job->attempts]);

        $this->assertNull($svc->attempt($job->id), 'percobaan ke-3 berhasil');
        $job->refresh();
        $this->assertSame(['done', 3], [$job->status, $job->attempts]);
        $this->assertNull($job->last_error);

        $this->assertSame(2, \DB::table('audit_logs')->where('action', 'media.youtube_upload_retry')->count());
        $this->assertSame(1, MediaExternalLink::query()->count());
    }

    public function test_gagal_final_setelah_percobaan_habis_lalu_diulang_manual(): void
    {
        $this->gateway->failTimes = 3;
        $asset = $this->video();
        $svc = app(YouTubeUploads::class);
        $job = $svc->enqueue($this->owner->id, $asset, 'Judul', '', 'private', true);
        $svc->attempt($job->id);
        $svc->attempt($job->id);

        $job->refresh();
        $this->assertSame(['failed', 3], [$job->status, $job->attempts]);
        $this->assertNotNull($job->finished_at);
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.youtube_upload_failed', 'subject_id' => $job->id]);
        $this->assertDatabaseHas('notifications', ['user_id' => $this->owner->id, 'type' => 'media.youtube_failed']);
        $this->assertNull($svc->attempt($job->id), 'gagal-final tidak dicoba lagi otomatis');
        $this->assertSame(3, $this->gateway->calls);

        $this->actingAs($this->owner)->post("/gallery/uploads/{$job->id}/retry")->assertRedirect()->assertSessionHas('status');

        $job->refresh();
        $this->assertSame(['done', 1], [$job->status, $job->attempts], 'percobaan dimulai ulang dari 0');
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.upload_retried', 'subject_id' => $job->id]);
    }

    public function test_job_yang_selesai_idempoten_dan_pesan_galat_dipendekkan(): void
    {
        $this->gateway->failTimes = 1;
        $this->gateway->failMessage = str_repeat("galat panjang\n", 100);
        $asset = $this->video();
        $svc = app(YouTubeUploads::class);
        $job = $svc->enqueue($this->owner->id, $asset, 'J', '', 'private', true);

        $this->assertLessThanOrEqual(201, mb_strlen((string) $job->refresh()->last_error));
        $this->assertStringNotContainsString("\n", (string) $job->last_error);

        $svc->attempt($job->id);
        $calls = $this->gateway->calls;
        $this->assertNull($svc->attempt($job->id));
        $this->assertSame($calls, $this->gateway->calls, 'tidak mengunggah dua kali');
        $this->assertSame(1, MediaExternalLink::query()->count());
    }

    public function test_persetujuan_privasi_dan_jenis_media_divalidasi(): void
    {
        $asset = $this->video();
        $photo = $this->photo($this->owner);

        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form(['consent' => null]))->assertSessionHasErrors('consent');
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form(['privacy' => 'rahasia']))->assertSessionHasErrors('privacy');
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form(['title' => '']))->assertSessionHasErrors('title');
        $this->actingAs($this->owner)->post("/gallery/{$photo->id}/youtube", $this->form())->assertSessionHasErrors('asset');
        $this->assertSame(0, UploadJob::query()->count());
        $this->assertSame(0, $this->gateway->calls);

        $this->expectException(DomainRuleViolation::class);
        app(YouTubeUploads::class)->enqueue($this->owner->id, $asset, 'J', '', 'private', false);
    }

    public function test_integrasi_belum_aktif_atau_akun_belum_terhubung_ditolak_tanpa_job(): void
    {
        $asset = $this->video();

        $this->gateway->connected = false;
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form())->assertSessionHasErrors('youtube');

        unset($this->app[YouTubeGateway::class]);
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form())->assertSessionHasErrors('youtube');
        $this->actingAs($this->owner)->get("/gallery/{$asset->id}")->assertOk()->assertSee('Integrasi belum aktif');
        $this->assertSame(0, UploadJob::query()->count());
    }

    public function test_pengguna_tanpa_hak_tidak_dapat_mengunggah_video_orang_lain_atau_privat(): void
    {
        $rani = $this->actingMember('member', 'Rani');
        $child = $this->actingMember('child', 'Anak');
        $privateVideo = $this->video($rani, DataClassification::Private);
        $sharedVideo = $this->video($rani);
        $sharedVideo->update(['sha256' => hash('sha256', 'lain')]);

        $this->actingAs($this->owner)->post("/gallery/{$privateVideo->id}/youtube", $this->form())->assertNotFound();
        $this->actingAs($child)->post("/gallery/{$sharedVideo->id}/youtube", $this->form())->assertForbidden();
        $this->assertSame(0, UploadJob::query()->count());
        $this->assertSame(0, $this->gateway->calls);
    }

    public function test_idor_job_dan_hanya_job_gagal_dapat_diulang(): void
    {
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreign = $this->store($stranger, 'v.mp4', $this->mp4(), household: $other);
        $foreignJob = UploadJob::query()->create(['household_id' => $other->id, 'media_asset_id' => $foreign->id, 'user_id' => $stranger->id, 'status' => 'failed', 'attempts' => 3]);

        $this->actingAs($this->owner)->post("/gallery/uploads/{$foreignJob->id}/retry")->assertNotFound();
        $this->assertSame('failed', $foreignJob->refresh()->status);

        $asset = $this->video();
        $job = app(YouTubeUploads::class)->enqueue($this->owner->id, $asset, 'J', '', 'private', true);   // sukses → done
        $this->actingAs($this->owner)->post("/gallery/uploads/{$job->id}/retry")->assertSessionHasErrors('job');

        $rani = $this->actingMember('member', 'Rani');
        $failed = UploadJob::query()->create(['household_id' => $this->household->id, 'media_asset_id' => $asset->id, 'user_id' => $this->owner->id, 'status' => 'failed', 'attempts' => 3, 'params' => ['title' => 'J', 'privacy' => 'private']]);
        $this->actingAs($rani)->post("/gallery/uploads/{$failed->id}/retry")->assertForbidden();
    }

    public function test_job_tidak_berjalan_ganda_untuk_video_yang_sama(): void
    {
        $asset = $this->video();
        UploadJob::query()->create(['household_id' => $this->household->id, 'media_asset_id' => $asset->id, 'user_id' => $this->owner->id, 'status' => 'queued', 'params' => ['title' => 'J']]);

        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/youtube", $this->form())->assertSessionHasErrors('asset');
        $this->assertSame(1, UploadJob::query()->count());
    }

    public function test_media_yang_hilang_menggagalkan_job_dan_halaman_menampilkan_status_dan_retry(): void
    {
        $asset = $this->video();
        $job = UploadJob::query()->create(['household_id' => $this->household->id, 'media_asset_id' => $asset->id, 'user_id' => $this->owner->id, 'status' => 'failed', 'attempts' => 3, 'last_error' => 'kuota habis', 'params' => ['title' => 'J']]);

        $page = $this->actingAs($this->owner)->get("/gallery/{$asset->id}")->assertOk();
        $page->assertSee('kuota habis')->assertSee('percobaan 3/3')->assertSee('Coba lagi');

        $asset->update(['status' => 'failed']);
        $queued = UploadJob::query()->create(['household_id' => $this->household->id, 'media_asset_id' => $asset->id, 'user_id' => $this->owner->id, 'status' => 'queued', 'params' => ['title' => 'J']]);
        $this->assertNull(app(YouTubeUploads::class)->attempt($queued->id));
        $this->assertSame('failed', $queued->refresh()->status);
        $this->assertSame(0, $this->gateway->calls);
        $this->assertNotNull($job);
    }
}
