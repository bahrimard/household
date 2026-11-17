<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Media\Application\AlbumService;
use App\Modules\Media\Infrastructure\MediaDashboardWidget;
use App\Modules\Media\Infrastructure\MediaSearchProvider;
use App\Modules\Media\Models\Album;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaMetadata;
use App\Shared\Domain\DataClassification;
use App\Shared\Support\DashboardWidget;
use App\Shared\Support\NavRegistry;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\World;

final class GalleryTest extends MediaTestCase
{
    private function link(MediaAsset $a): string
    {
        return route('gallery.show', $a->id);
    }

    public function test_galeri_menampilkan_media_rumah_tangga_dan_menyaring_berdasarkan_jenis_pencarian_dan_pemilik(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $photo = $this->store($this->owner, 'pantai.jpg', $this->jpeg());
        $video = $this->store($member, 'klip-ulang-tahun.mp4', $this->mp4());
        $photo->update(['caption' => 'Sunset indah']);

        $all = $this->actingAs($this->owner)->get('/gallery')->assertOk();
        $all->assertSee($this->link($photo), false)->assertSee($this->link($video), false);

        $this->actingAs($this->owner)->get('/gallery?type=video')->assertSee($this->link($video), false)->assertDontSee($this->link($photo), false);
        $this->actingAs($this->owner)->get('/gallery?q=sunset')->assertSee($this->link($photo), false)->assertDontSee($this->link($video), false);
        $this->actingAs($this->owner)->get('/gallery?q=ulang')->assertSee($this->link($video), false)->assertDontSee($this->link($photo), false);
        $this->actingAs($this->owner)->get('/gallery?person='.World::personId($member))->assertSee($this->link($video), false)->assertDontSee($this->link($photo), false);
        $this->actingAs($this->owner)->get('/gallery?q=%25')->assertDontSee($this->link($photo), false);
        $this->actingAs($this->owner)->get('/gallery?type=ngawur')->assertSessionHasErrors('type');
    }

    public function test_filter_tanggal_memakai_waktu_pengambilan_bila_ada(): void
    {
        $old = $this->photo($this->owner);
        $new = $this->photo($this->owner);
        $old->update(['captured_at' => '2020-05-05 10:00:00']);
        $new->update(['captured_at' => '2026-06-06 10:00:00']);

        $r = $this->actingAs($this->owner)->get('/gallery?from=2026-01-01&to=2026-12-31');
        $r->assertSee($this->link($new), false)->assertDontSee($this->link($old), false);
        $r = $this->actingAs($this->owner)->get('/gallery?to=2020-05-05');
        $r->assertSee($this->link($old), false)->assertDontSee($this->link($new), false);
    }

    public function test_daftar_dan_pencarian_tidak_memuat_media_privat_orang_lain_tetapi_pemilik_melihatnya(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $secret = $this->store($member, 'rahasia-rani.jpg', $this->jpeg(), DataClassification::Private);
        $shared = $this->store($member, 'umum-rani.jpg', $this->jpeg());

        $this->actingAs($member)->get('/gallery')->assertSee($this->link($secret), false)->assertSee($this->link($shared), false);
        $ownerList = $this->actingAs($this->owner)->get('/gallery')->assertSee($this->link($shared), false);
        $ownerList->assertDontSee($this->link($secret), false)->assertDontSee('rahasia-rani', false);
        $this->actingAs($this->owner)->get('/gallery?q=rahasia')->assertDontSee($this->link($secret), false);
        $this->actingAs($this->owner)->get("/gallery/{$secret->id}")->assertNotFound();

        $search = app(MediaSearchProvider::class);
        $this->assertSame([], $search->search($this->owner->id, $this->household->id, 'rahasia'));
        $this->assertSame(['rahasia-rani.jpg'], array_map(fn ($r) => $r->title, $search->search($member->id, $this->household->id, 'rahasia')));
    }

    public function test_idor_media_rumah_tangga_lain_tidak_terlihat_di_daftar_maupun_detail_dan_tidak_dapat_diubah(): void
    {
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreign = $this->photo($stranger, DataClassification::Shared, $other);
        $mine = $this->photo($this->owner);

        $this->actingAs($this->owner)->get('/gallery')->assertSee($this->link($mine), false)->assertDontSee($this->link($foreign), false);
        $this->actingAs($this->owner)->get("/gallery/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->owner)->put("/gallery/{$foreign->id}", ['classification' => 'shared', 'caption' => 'diretas'])->assertNotFound();
        $this->actingAs($this->owner)->delete("/gallery/{$foreign->id}")->assertNotFound();
        $this->actingAs($this->owner)->post("/gallery/{$foreign->id}/share", ['person_id' => World::personId($this->owner)])->assertNotFound();
        $this->assertNull($foreign->refresh()->caption);
        $this->assertSame(2, MediaAsset::query()->count());
    }

    public function test_gps_hanya_terlihat_oleh_pemilik_media(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $asset = $this->photo($this->owner);
        MediaMetadata::query()->updateOrCreate(['media_asset_id' => $asset->id], ['gps_lat' => '-6.2000000', 'gps_lng' => '106.8166667', 'exif' => ['Make' => 'Canon', 'Model' => 'R5']]);

        $this->actingAs($this->owner)->get("/gallery/{$asset->id}")->assertOk()->assertSee('-6.2000000')->assertSee('Lokasi (GPS)');
        $other = $this->actingAs($member)->get("/gallery/{$asset->id}")->assertOk();
        $other->assertDontSee('-6.2000000')->assertDontSee('106.8166667')->assertDontSee('Lokasi (GPS)')->assertSee('Canon');
    }

    public function test_ubah_keterangan_dan_klasifikasi_diaudit(): void
    {
        $asset = $this->photo($this->owner);

        $this->actingAs($this->owner)->put("/gallery/{$asset->id}", ['caption' => 'Hari pertama', 'classification' => 'private'])->assertRedirect();

        $asset->refresh();
        $this->assertSame('Hari pertama', $asset->caption);
        $this->assertSame('private', $asset->classification);
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.classification_changed', 'subject_id' => $asset->id]);

        $this->actingAs($this->owner)->put("/gallery/{$asset->id}", ['caption' => 'x', 'classification' => 'rahasia-banget'])->assertSessionHasErrors('classification');
    }

    public function test_hak_kelola_anggota_hanya_atas_miliknya_admin_atas_media_bersama_bukan_privat(): void
    {
        $rani = $this->actingMember('member', 'Rani');
        $dedi = $this->actingMember('member', 'Dedi');
        $admin = $this->actingMember('admin', 'Admin');
        $shared = $this->photo($rani);
        $private = $this->photo($rani, DataClassification::Private);

        $this->actingAs($dedi)->put("/gallery/{$shared->id}", ['caption' => 'x', 'classification' => 'shared'])->assertForbidden();
        $this->actingAs($dedi)->delete("/gallery/{$shared->id}")->assertForbidden();
        $this->actingAs($admin)->put("/gallery/{$shared->id}", ['caption' => 'dimoderasi', 'classification' => 'shared'])->assertRedirect();
        $this->assertSame('dimoderasi', $shared->refresh()->caption);

        $this->actingAs($admin)->put("/gallery/{$private->id}", ['caption' => 'x', 'classification' => 'shared'])->assertNotFound();
        $this->actingAs($this->owner)->delete("/gallery/{$private->id}")->assertNotFound();
        $this->actingAs($rani)->delete("/gallery/{$private->id}")->assertRedirect(route('gallery.index'));
        $this->assertSame(1, MediaAsset::query()->count());
    }

    public function test_menghapus_media_membersihkan_berkas_thumbnail_berbagi_dan_diaudit(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $asset = $this->photo($this->owner);
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($member)])->assertRedirect();
        $path = $asset->path;
        $thumb = (string) $asset->thumb_path;
        Storage::disk('media_test')->assertExists($path);

        $this->actingAs($this->owner)->delete("/gallery/{$asset->id}")->assertRedirect(route('gallery.index'));

        $this->assertSame(0, MediaAsset::query()->count());
        Storage::disk('media_test')->assertMissing($path);
        Storage::disk('media_test')->assertMissing($thumb);
        $this->assertNotNull(DB::table('data_sharing_policies')->where('resource_id', $asset->id)->value('revoked_at'));
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.deleted', 'subject_id' => $asset->id]);
    }

    public function test_berbagi_membuat_kebijakan_akses_dan_cermin_serta_validasi_penerima(): void
    {
        $member = $this->actingMember('member', 'Rani');
        $asset = $this->photo($this->owner, DataClassification::Private);
        $stranger = World::user('Asing');
        World::household($stranger);

        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($stranger)])->assertSessionHasErrors('person_id');
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($this->owner)])->assertSessionHasErrors('person_id');
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => 'bukan-uuid'])->assertSessionHasErrors('person_id');

        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($member)])->assertRedirect();
        $this->actingAs($this->owner)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($member)])->assertRedirect(); // idempoten

        $this->assertSame(1, DB::table('media_shares')->where('media_asset_id', $asset->id)->count());
        $this->assertDatabaseHas('data_sharing_policies', ['resource_type' => 'media_asset', 'resource_id' => $asset->id, 'grantee_type' => 'person', 'permission' => 'view']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'sharing.granted', 'subject_id' => $asset->id]);

        $this->actingAs($member)->get('/gallery')->assertSee($this->link($asset), false);
        $this->actingAs($member)->get("/gallery/{$asset->id}")->assertOk();
        $this->actingAs($member)->post("/gallery/{$asset->id}/share", ['person_id' => World::personId($member)])->assertForbidden();
    }

    // ---- album ----

    public function test_album_dibuat_diisi_dan_dilihat_dengan_penyaringan_akses(): void
    {
        $rani = $this->actingMember('member', 'Rani');
        $public = $this->photo($this->owner);
        $secret = $this->photo($rani, DataClassification::Private);

        $this->actingAs($this->owner)->post('/gallery/albums', ['name' => 'Liburan 2026'])->assertRedirect();
        $album = Album::query()->firstOrFail();

        $this->actingAs($this->owner)->post("/gallery/albums/{$album->id}/items", ['asset_id' => $public->id])->assertRedirect();
        // Rani menambahkan foto privatnya sendiri ke album bersama.
        $this->actingAs($rani)->post("/gallery/albums/{$album->id}/items", ['asset_id' => $secret->id])->assertRedirect();
        // Pemilik rumah tangga tidak boleh memasukkan media privat Rani.
        $this->actingAs($this->owner)->post("/gallery/albums/{$album->id}/items", ['asset_id' => $secret->id])->assertForbidden();

        $this->assertSame(2, DB::table('album_items')->where('album_id', $album->id)->count());
        $ownerView = $this->actingAs($this->owner)->get("/gallery/albums/{$album->id}")->assertOk();
        $ownerView->assertSee($this->link($public), false)->assertDontSee($this->link($secret), false);
        $this->actingAs($rani)->get("/gallery/albums/{$album->id}")->assertSee($this->link($secret), false);
        $this->actingAs($this->owner)->get('/gallery?album='.$album->id)->assertSee($this->link($public), false)->assertDontSee($this->link($secret), false);
        $this->actingAs($this->owner)->get('/gallery/albums')->assertOk()->assertSee('Liburan 2026');
    }

    public function test_idor_album_lintas_rumah_tangga_dan_hak_menghapus_album(): void
    {
        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreignAlbum = app(AlbumService::class)->create($stranger->id, $other->id, 'Album Asing', null);
        $mine = $this->photo($this->owner);

        $this->actingAs($this->owner)->get("/gallery/albums/{$foreignAlbum->id}")->assertNotFound();
        $this->actingAs($this->owner)->post("/gallery/albums/{$foreignAlbum->id}/items", ['asset_id' => $mine->id])->assertNotFound();
        $this->actingAs($this->owner)->delete("/gallery/albums/{$foreignAlbum->id}")->assertNotFound();

        $rani = $this->actingMember('member', 'Rani');
        $dedi = $this->actingMember('member', 'Dedi');
        $album = app(AlbumService::class)->create($rani->id, $this->household->id, 'Album Rani', null);
        $this->actingAs($dedi)->delete("/gallery/albums/{$album->id}")->assertForbidden();
        $this->actingAs($this->owner)->delete("/gallery/albums/{$album->id}")->assertRedirect(route('gallery.albums'));
        $this->assertSame(0, Album::query()->where('household_id', $this->household->id)->count());
    }

    public function test_anak_tidak_dapat_membuat_album_dan_media_asing_tidak_dapat_masuk_album(): void
    {
        $child = $this->actingMember('child', 'Anak');
        $this->actingAs($child)->post('/gallery/albums', ['name' => 'Album Anak'])->assertForbidden();

        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $foreign = $this->photo($stranger, DataClassification::Shared, $other);
        $album = app(AlbumService::class)->create($this->owner->id, $this->household->id, 'Album', null);
        $this->actingAs($this->owner)->post("/gallery/albums/{$album->id}/items", ['asset_id' => $foreign->id])->assertNotFound();
    }

    // ---- platform ----

    public function test_navigasi_widget_dan_izin_terdaftar(): void
    {
        $nav = app(NavRegistry::class)->all();
        $this->assertSame([70, 'activities.view'], [$nav['activities']['order'], $nav['activities']['permission']]);
        $this->assertSame([80, 'media.view'], [$nav['gallery']['order'], $nav['gallery']['permission']]);

        foreach (['media.view' => ['owner', 'admin', 'member', 'child'], 'media.upload' => ['owner', 'admin', 'member'], 'media.manage' => ['owner', 'admin'],
            'activities.view' => ['owner', 'admin', 'member', 'child'], 'activities.manage' => ['owner', 'admin', 'member']] as $perm => $roles) {
            $got = DB::table('role_permissions as rp')->join('roles as r', 'r.id', '=', 'rp.role_id')->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('p.key', $perm)->pluck('r.key')->all();
            $this->assertEqualsCanonicalizing($roles, $got, $perm);
        }

        $this->photo($this->owner);
        $this->actingAs($this->owner)->get('/')->assertOk()->assertSee('1 media');
        $this->assertNotEmpty(array_filter(iterator_to_array(app()->tagged(DashboardWidget::TAG)), fn ($w) => $w instanceof MediaDashboardWidget));
    }

    public function test_ekspor_data_pribadi_dan_anonimisasi_akun(): void
    {
        $asset = $this->store($this->owner, 'foto-pribadi-budi.jpg', $this->jpeg());
        $asset->update(['caption' => 'Anak saya']);
        MediaMetadata::query()->updateOrCreate(['media_asset_id' => $asset->id], ['gps_lat' => '-6.2', 'gps_lng' => '106.8', 'exif' => ['Make' => 'X']]);

        $exporter = collect(iterator_to_array(app()->tagged(PersonalDataExporter::TAG)))->first(fn ($e) => $e->key() === 'media');
        $export = $exporter->export($this->owner->id);
        $this->assertSame('foto-pribadi-budi.jpg', $export['media_assets'][0]->original_name);
        $this->assertNotNull($export['media_assets'][0]->gps_lat);

        event(new UserAnonymized($this->owner->id));

        $asset->refresh();
        $this->assertStringStartsWith('berkas-', $asset->original_name);
        $this->assertStringEndsWith('.jpg', $asset->original_name);
        $this->assertNull($asset->caption);
        $meta = MediaMetadata::query()->where('media_asset_id', $asset->id)->firstOrFail();
        $this->assertNull($meta->gps_lat);
        $this->assertNull($meta->exif);
    }

    public function test_verifikasi_integritas_menandai_berkas_yang_berubah_atau_hilang(): void
    {
        $ok = $this->photo($this->owner);
        $tampered = $this->photo($this->owner);
        $missing = $this->photo($this->owner);
        Storage::disk('media_test')->put($tampered->path, 'diubah pihak lain');
        Storage::disk('media_test')->delete($missing->path);

        $this->artisan('media:verify-integrity')->expectsOutputToContain('bermasalah: 2')->assertFailed();

        $this->assertSame('ready', $ok->refresh()->status);
        $this->assertSame('failed', $tampered->refresh()->status);
        $this->assertSame('failed', $missing->refresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.integrity_failed', 'subject_id' => $tampered->id]);
        $this->actingAs($this->owner)->get("/gallery/{$tampered->id}/download")->assertForbidden();
    }

    public function test_perintah_verifikasi_terjadwal_harian(): void
    {
        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains($e->command, 'media:verify-integrity'));

        $this->assertCount(1, $events);
        $this->assertSame('15 3 * * *', $events->first()->expression);
    }

    public function test_pengguna_tanpa_izin_galeri_ditolak(): void
    {
        $external = $this->actingMember('external', 'Kerabat');

        $this->actingAs($external)->get('/gallery')->assertForbidden();
        $this->actingAs($external)->get('/activities')->assertForbidden();
    }
}
