<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\MediaService;
use App\Modules\Media\Domain\JpegExifStripper;
use App\Shared\Domain\DataClassification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\World;

final class DownloadTest extends MediaTestCase
{
    private function jpegWithExif(): string
    {
        $payload = "Exif\0\0II*\0".str_repeat('GPS-DATA!', 5);
        $app1 = "\xFF\xE1".pack('n', strlen($payload) + 2).$payload;

        return "\xFF\xD8".$app1.substr($this->jpeg(), 2);
    }

    public function test_anggota_mengunduh_media_bersama_dan_akses_tercatat(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $bytes = $this->jpeg(3);
        $asset = $this->store($this->owner, 'liburan.jpg', $bytes);

        $response = $this->actingAs($member)->get("/gallery/{$asset->id}/download");

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('liburan.jpg', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertSame($bytes, $response->getContent());
        $this->assertDatabaseHas('file_access_logs', ['file_id' => $asset->id, 'user_id' => $member->id, 'action' => 'download', 'household_id' => $this->household->id]);
    }

    public function test_video_mendukung_range_dan_206(): void
    {
        $bytes = $this->mp4(5000);
        $asset = $this->store($this->owner, 'klip.mp4', $bytes);
        $size = strlen($bytes);

        $full = $this->actingAs($this->owner)->get("/gallery/{$asset->id}/file");
        $full->assertOk()->assertHeader('Accept-Ranges', 'bytes')->assertHeader('Content-Length', (string) $size);
        $this->assertSame($bytes, $full->streamedContent());

        $part = $this->actingAs($this->owner)->withHeaders(['Range' => 'bytes=0-9'])->get("/gallery/{$asset->id}/file");
        $part->assertStatus(206)->assertHeader('Content-Range', "bytes 0-9/{$size}")->assertHeader('Content-Length', '10');
        $this->assertSame(substr($bytes, 0, 10), $part->streamedContent());

        $mid = $this->actingAs($this->owner)->withHeaders(['Range' => 'bytes=100-199'])->get("/gallery/{$asset->id}/file");
        $mid->assertStatus(206);
        $this->assertSame(substr($bytes, 100, 100), $mid->streamedContent());

        $tail = $this->actingAs($this->owner)->withHeaders(['Range' => 'bytes=-50'])->get("/gallery/{$asset->id}/file");
        $tail->assertStatus(206)->assertHeader('Content-Range', 'bytes '.($size - 50).'-'.($size - 1)."/{$size}");
        $this->assertSame(substr($bytes, -50), $tail->streamedContent());

        $this->actingAs($this->owner)->withHeaders(['Range' => "bytes={$size}-"])->get("/gallery/{$asset->id}/file")
            ->assertStatus(416)->assertHeader('Content-Range', "bytes */{$size}");
    }

    public function test_foto_dan_pdf_inline_sedangkan_dokumen_teks_selalu_attachment(): void
    {
        $photo = $this->store($this->owner, 'a.png', $this->png());
        $pdf = $this->store($this->owner, 'b.pdf', $this->pdf());
        $txt = $this->store($this->owner, 'c.txt', 'catatan biasa '.random_int(1, 99999));

        $this->assertStringStartsWith('inline', (string) $this->actingAs($this->owner)->get("/gallery/{$photo->id}/file")->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('inline', (string) $this->actingAs($this->owner)->get("/gallery/{$pdf->id}/file")->headers->get('Content-Disposition'));

        $t = $this->actingAs($this->owner)->get("/gallery/{$txt->id}/file");
        $this->assertStringStartsWith('attachment', (string) $t->headers->get('Content-Disposition'));
        $this->assertSame('application/octet-stream', $t->headers->get('Content-Type'));
        $this->assertStringContainsString('sandbox', (string) $t->headers->get('Content-Security-Policy'));
    }

    public function test_tamu_dan_bukan_anggota_ditolak_serta_idor_lintas_rumah_tangga_dicatat(): void
    {
        $asset = $this->photo($this->owner);

        $this->get("/gallery/{$asset->id}/download")->assertRedirect('/login');

        $stranger = World::user('Asing');
        $strangerHousehold = World::household($stranger);
        $this->actingAs($stranger)->get("/gallery/{$asset->id}/download")->assertNotFound();
        $this->actingAs($stranger)->get("/gallery/{$asset->id}/file")->assertNotFound();
        $this->actingAs($stranger)->get("/gallery/{$asset->id}")->assertNotFound();

        $this->assertDatabaseHas('file_access_logs', ['file_id' => $asset->id, 'user_id' => $stranger->id, 'action' => 'denied_download', 'household_id' => $strangerHousehold->id]);
        $this->assertDatabaseMissing('file_access_logs', ['file_id' => $asset->id, 'action' => 'download']);

        $loner = World::user('Sendirian');
        $this->actingAs($loner)->get("/gallery/{$asset->id}/download")->assertRedirect(route('households.create'));

        $this->actingAs($this->owner)->get('/gallery/'.Str::uuid().'/download')->assertNotFound();
    }

    public function test_media_privat_hanya_untuk_pemilik_bukan_owner_atau_admin_rumah_tangga(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $admin = $this->actingMember('admin', 'Admin');
        $asset = $this->photo($member, DataClassification::Private);

        $this->actingAs($member)->get("/gallery/{$asset->id}/download")->assertOk();
        $this->actingAs($this->owner)->get("/gallery/{$asset->id}/download")->assertForbidden();
        $this->actingAs($admin)->get("/gallery/{$asset->id}/download")->assertForbidden();
        $this->actingAs($admin)->get("/gallery/{$asset->id}/thumb")->assertForbidden();

        $this->assertDatabaseHas('file_access_logs', ['file_id' => $asset->id, 'user_id' => $this->owner->id, 'action' => 'denied_download']);
        $this->assertDatabaseHas('file_access_logs', ['file_id' => $asset->id, 'user_id' => $admin->id, 'action' => 'denied_thumb']);
        $this->assertSame(1, DB::table('file_access_logs')->where('file_id', $asset->id)->where('action', 'download')->count());
    }

    public function test_media_sangat_sensitif_sama_ketatnya_dan_berbagi_eksplisit_memberi_akses_lalu_dapat_dicabut(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $friend = $this->actingMember('member', 'Teman');
        $asset = $this->photo($member, DataClassification::HighlySensitive);
        $this->actingAs($friend)->get("/gallery/{$asset->id}/download")->assertForbidden();

        app(MediaService::class)->share($member->id, $asset, World::personId($friend));
        $this->actingAs($friend)->get("/gallery/{$asset->id}/download")->assertOk();
        $this->actingAs($this->owner)->get("/gallery/{$asset->id}/download")->assertForbidden();

        $shareId = (string) DB::table('media_shares')->where('media_asset_id', $asset->id)->value('id');
        app(MediaService::class)->unshare($member->id, $asset, $shareId);
        $this->actingAs($friend)->get("/gallery/{$asset->id}/download")->assertForbidden();
    }

    public function test_anak_hanya_mengakses_media_yang_dibagikan_atau_dari_aktivitas_yang_diikuti(): void
    {
        $child = $this->actingMember('child', 'Anak');
        $childPerson = World::personId($child);
        $plain = $this->photo($this->owner);
        $sharedToChild = $this->photo($this->owner);
        $inActivity = $this->photo($this->owner);
        $privateInActivity = $this->photo($this->owner, DataClassification::Private);

        $activity = app(ActivityService::class)->create($this->owner->id, $this->household->id, ['title' => 'Liburan', 'starts_on' => '2026-12-01'], [$childPerson]);
        $inActivity->update(['activity_id' => $activity->id]);
        $privateInActivity->update(['activity_id' => $activity->id]);
        app(MediaService::class)->share($this->owner->id, $sharedToChild, $childPerson);

        $this->actingAs($child)->get("/gallery/{$plain->id}/download")->assertForbidden();
        $this->actingAs($child)->get("/gallery/{$sharedToChild->id}/download")->assertOk();
        $this->actingAs($child)->get("/gallery/{$inActivity->id}/download")->assertOk();
        $this->actingAs($child)->get("/gallery/{$privateInActivity->id}/download")->assertForbidden();

        $list = $this->actingAs($child)->get('/gallery')->assertOk();
        $list->assertSee(route('gallery.show', $sharedToChild->id), false)->assertSee(route('gallery.show', $inActivity->id), false);
        $list->assertDontSee(route('gallery.show', $plain->id), false)->assertDontSee(route('gallery.show', $privateInActivity->id), false);
        $this->actingAs($child)->get("/gallery/{$plain->id}")->assertNotFound();
    }

    public function test_exif_gps_dibuang_untuk_penonton_selain_pemilik(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $withExif = $this->jpegWithExif();
        $this->assertTrue(JpegExifStripper::hasExif($withExif));
        $asset = $this->store($this->owner, 'gps.jpg', $withExif);

        $ownerView = $this->actingAs($this->owner)->get("/gallery/{$asset->id}/download");
        $this->assertSame($withExif, $ownerView->streamedContent(), 'pemilik menerima berkas asli');

        $memberView = $this->actingAs($member)->get("/gallery/{$asset->id}/download");
        $this->assertStringNotContainsString('GPS-DATA!', (string) $memberView->getContent());
        $this->assertFalse(JpegExifStripper::hasExif((string) $memberView->getContent()));
    }

    public function test_thumbnail_dilayani_dengan_otorisasi(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $photo = $this->photo($this->owner);
        $doc = $this->store($this->owner, 'x.pdf', $this->pdf());

        $thumb = $this->actingAs($member)->get("/gallery/{$photo->id}/thumb")->assertOk();
        $this->assertSame('image/jpeg', $thumb->headers->get('Content-Type'));
        $this->assertNotFalse(getimagesizefromstring((string) $thumb->getContent()));
        $this->actingAs($member)->get("/gallery/{$doc->id}/thumb")->assertNotFound();

        $stranger = World::user('Asing');
        World::household($stranger);
        $this->actingAs($stranger)->get("/gallery/{$photo->id}/thumb")->assertNotFound();
    }

    public function test_tidak_ada_url_publik_jalur_penyimpanan_tidak_bocor_ke_halaman(): void
    {
        $asset = $this->photo($this->owner);

        $page = $this->actingAs($this->owner)->get("/gallery/{$asset->id}")->assertOk();
        $page->assertDontSee($asset->path, false)->assertDontSee($asset->sha256, false);
        $this->actingAs($this->owner)->get('/gallery')->assertDontSee($asset->path, false);
        $this->assertContains($this->actingAs($this->owner)->get('/storage/'.$asset->path)->getStatusCode(), [403, 404], 'tidak ada URL publik langsung ke berkas');
    }

    public function test_pengguna_yang_dikeluarkan_dari_rumah_tangga_langsung_kehilangan_akses(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $asset = $this->photo($this->owner);
        $this->actingAs($member)->get("/gallery/{$asset->id}/download")->assertOk();

        DB::table('household_members')->where('person_id', World::personId($member))->update(['status' => 'removed']);
        app('auth')->forgetGuards();

        $this->actingAs($member)->get("/gallery/{$asset->id}/download")->assertRedirect(route('households.create'));
    }
}
