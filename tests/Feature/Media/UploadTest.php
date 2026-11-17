<?php

declare(strict_types=1);

namespace Tests\Feature\Media;

use App\Modules\Media\Application\ActivityService;
use App\Modules\Media\Application\AlbumService;
use App\Modules\Media\Contracts\MalwareScanner;
use App\Modules\Media\Contracts\MediaLibrary;
use App\Modules\Media\Infrastructure\ClamAvScanner;
use App\Modules\Media\Infrastructure\NullScanner;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Media\Models\MediaMetadata;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Media\Fakes\FlagEicarScanner;
use Tests\Support\World;

final class UploadTest extends MediaTestCase
{
    public function test_unggah_foto_valid_disimpan_dengan_nama_acak_di_disk_media_dan_diaudit(): void
    {
        $asset = $this->store($this->owner, 'Liburan Pantai Bali.JPG', $this->jpeg(1, 64, 48));

        $this->assertSame('photo', $asset->type);
        $this->assertSame('image/jpeg', $asset->mime);
        $this->assertSame('ready', $asset->status);
        $this->assertSame('Liburan Pantai Bali.JPG', $asset->original_name);
        $this->assertSame('media_test', $asset->disk);
        $this->assertMatchesRegularExpression('#^households/'.$this->household->id.'/\d{4}/\d{2}/[0-9a-f-]{36}\.jpg$#', $asset->path);
        $this->assertStringNotContainsString('Liburan', $asset->path);
        Storage::disk('media_test')->assertExists($asset->path);
        $this->assertSame(hash('sha256', (string) Storage::disk('media_test')->get($asset->path)), $asset->sha256);
        $this->assertSame(World::personId($this->owner), $asset->owner_person_id);

        $this->assertDatabaseHas('audit_logs', ['action' => 'media.uploaded', 'subject_id' => $asset->id, 'household_id' => $this->household->id]);
    }

    public function test_metadata_dimensi_dan_thumbnail_dibuat_untuk_foto(): void
    {
        $asset = $this->store($this->owner, 'a.jpg', $this->jpeg(2, 800, 600));

        $meta = MediaMetadata::query()->where('media_asset_id', $asset->id)->firstOrFail();
        $this->assertSame([800, 600], [$meta->width, $meta->height]);
        $this->assertNull($meta->gps_lat);
        $this->assertNotNull($asset->thumb_path);
        Storage::disk('media_test')->assertExists($asset->thumb_path);
        [$tw, $th] = getimagesizefromstring((string) Storage::disk('media_test')->get($asset->thumb_path));
        $this->assertLessThanOrEqual(480, max($tw, $th));
    }

    public function test_video_audio_dan_dokumen_diterima_sesuai_jenisnya(): void
    {
        $this->assertSame('video', $this->store($this->owner, 'klip.mp4', $this->mp4())->type);
        $this->assertSame('document', $this->store($this->owner, 'surat.pdf', $this->pdf())->type);
        $this->assertSame('photo', $this->store($this->owner, 'x.png', $this->png())->type);
    }

    public function test_mime_palsu_dengan_ekstensi_jpg_ditolak(): void
    {
        foreach ([
            'shell.jpg' => '<?php system($_GET["c"]); ?>',
            'halaman.jpg' => '<html><script>alert(1)</script></html>',
            'gambar.png' => $this->jpeg(),                   // isi JPEG, ekstensi PNG
            'vektor.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>',
            'program.exe' => "MZ\x90\x00".str_repeat("\0", 100),
            'tanpaekstensi' => $this->jpeg(),
            'dokumen.pdf' => 'ini bukan pdf sungguhan',
        ] as $name => $content) {
            try {
                $this->store($this->owner, $name, $content);
                $this->fail("{$name} seharusnya ditolak");
            } catch (DomainRuleViolation $e) {
                $this->assertSame('file', $e->field, $name);
            }
        }

        $this->assertSame(0, MediaAsset::query()->count());
        $this->assertSame([], Storage::disk('media_test')->allFiles());
    }

    public function test_file_terlalu_besar_ditolak_per_jenis(): void
    {
        config(['media.max_kb.photo' => 1]);

        try {
            $this->store($this->owner, 'besar.jpg', $this->jpeg(5, 600, 600));
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('melebihi batas', $e->getMessage());
        }
        $this->assertSame(0, MediaAsset::query()->count());

        $this->assertSame('document', $this->store($this->owner, 'ok.pdf', $this->pdf())->type, 'batas per jenis, dokumen tidak terpengaruh');
    }

    public function test_berkas_kosong_ditolak(): void
    {
        $this->expectException(DomainRuleViolation::class);
        $this->store($this->owner, 'kosong.jpg', '');
    }

    public function test_duplikat_dalam_rumah_tangga_yang_sama_ditolak_tetapi_boleh_di_rumah_tangga_lain(): void
    {
        $bytes = $this->jpeg(7);
        $this->store($this->owner, 'asli.jpg', $bytes);

        try {
            $this->store($this->owner, 'salinan.jpg', $bytes);
            $this->fail('seharusnya duplikat');
        } catch (DomainRuleViolation $e) {
            $this->assertSame('duplicate', $e->field);
        }
        $this->assertSame(1, MediaAsset::query()->count());

        $other = World::user('Tetangga');
        $otherHousehold = World::household($other);
        $copy = $this->store($other, 'salinan.jpg', $bytes, household: $otherHousehold);
        $this->assertSame($otherHousehold->id, $copy->household_id);
        $this->assertSame(2, MediaAsset::query()->count());
    }

    public function test_malware_terdeteksi_membuat_status_quarantined_dan_tidak_dilayani(): void
    {
        $this->app->instance(MalwareScanner::class, new FlagEicarScanner);

        $asset = $this->store($this->owner, 'dokumen.pdf', "%PDF-1.4\nEICAR-STANDARD-ANTIVIRUS-TEST-FILE\n%%EOF");

        $this->assertSame('quarantined', $asset->status);
        $this->assertStringStartsWith('quarantine/', $asset->path);
        $this->assertNull($asset->thumb_path);
        $this->assertDatabaseHas('audit_logs', ['action' => 'media.quarantined', 'subject_id' => $asset->id]);
        $this->assertDatabaseMissing('audit_logs', ['action' => 'media.uploaded', 'subject_id' => $asset->id]);

        $this->actingAs($this->owner)->get("/gallery/{$asset->id}/download")->assertForbidden();
        $this->actingAs($this->owner)->get("/gallery/{$asset->id}/file")->assertForbidden();
        $this->assertDatabaseHas('file_access_logs', ['file_id' => $asset->id, 'action' => 'denied_download']);
    }

    public function test_malware_lewat_media_library_melempar_pelanggaran_tetapi_tercatat_karantina(): void
    {
        $this->app->instance(MalwareScanner::class, new FlagEicarScanner);

        try {
            app(MediaLibrary::class)->store($this->household->id, World::personId($this->owner), $this->owner->id, $this->fake('x.pdf', "%PDF-1.4\nEICAR\n%%EOF"));
            $this->fail('seharusnya melempar');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('dikarantina', $e->getMessage());
        }
        $this->assertSame('quarantined', MediaAsset::query()->firstOrFail()->status);
    }

    public function test_pemindai_tidak_tersedia_menolak_unggahan_gagal_tertutup(): void
    {
        $scanner = new FlagEicarScanner;
        $scanner->down = true;
        $this->app->instance(MalwareScanner::class, $scanner);

        try {
            $this->store($this->owner, 'a.jpg', $this->jpeg());
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('Pemindai', $e->getMessage());
        }
        $this->assertSame(0, MediaAsset::query()->count());
        $this->assertSame([], Storage::disk('media_test')->allFiles());
    }

    public function test_pemilik_harus_anggota_aktif_dan_aktivitas_harus_di_rumah_tangga_sama(): void
    {
        $stranger = World::user('Asing');

        try {
            app(MediaLibrary::class)->store($this->household->id, World::personId($stranger), $stranger->id, $this->fake('a.jpg', $this->jpeg()));
            $this->fail('pemilik bukan anggota');
        } catch (DomainRuleViolation) {
            $this->assertSame(0, MediaAsset::query()->count());
        }

        $this->expectException(DomainRuleViolation::class);
        $this->store($this->owner, 'b.jpg', $this->jpeg(), activityId: (string) Str::uuid());
    }

    public function test_media_library_menyimpan_dan_menemukan_hanya_dalam_rumah_tangganya(): void
    {
        $lib = app(MediaLibrary::class);
        $view = $lib->store($this->household->id, World::personId($this->owner), $this->owner->id, $this->fake('lampiran.jpg', $this->jpeg()), DataClassification::Private);

        $this->assertSame('photo', $view->type);
        $this->assertSame('private', $view->classification);
        $this->assertSame('ready', $view->status);
        $this->assertSame($view->id, $lib->find($this->household->id, $view->id)?->id);

        $stranger = World::user('Asing');
        $other = World::household($stranger);
        $this->assertNull($lib->find($other->id, $view->id));
    }

    // ---- via web ----

    public function test_unggah_multi_berkas_lewat_web_campuran_valid_dan_tidak(): void
    {
        $good = $this->fake('ok.jpg', $this->jpeg());
        $bad = $this->fake('jahat.jpg', '<?php echo 1;');

        $this->actingAs($this->owner)->post('/gallery', ['files' => [$good, $bad], 'classification' => 'private'])
            ->assertRedirect()->assertSessionHas('status')->assertSessionHasErrors();

        $this->assertSame(1, MediaAsset::query()->count());
        $this->assertSame('private', MediaAsset::query()->value('classification'));
    }

    public function test_unggah_json_mengembalikan_hasil_per_berkas_dan_menandai_duplikat(): void
    {
        $bytes = $this->jpeg(11);
        $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('a.jpg', $bytes)]])
            ->assertOk()->assertJsonCount(1, 'uploaded')->assertJsonCount(0, 'errors');

        $dup = $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('a-lagi.jpg', $bytes)]]);
        $dup->assertStatus(422)->assertJsonPath('errors.0.duplicate', true);

        $mixed = $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('b.jpg', $this->jpeg()), $this->fake('c.exe', 'MZ')]]);
        $mixed->assertOk()->assertJsonCount(1, 'uploaded')->assertJsonCount(1, 'errors');
    }

    public function test_unggah_ke_album_dan_aktivitas_lewat_web(): void
    {
        $activity = app(ActivityService::class)->create($this->owner->id, $this->household->id, ['title' => 'Piknik', 'starts_on' => '2026-12-01']);
        $album = app(AlbumService::class)->create($this->owner->id, $this->household->id, 'Album A', null);

        $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('a.jpg', $this->jpeg())], 'album_id' => $album->id, 'activity_id' => $activity->id])->assertOk();

        $asset = MediaAsset::query()->firstOrFail();
        $this->assertSame($activity->id, $asset->activity_id);
        $this->assertSame(1, DB::table('album_items')->where('album_id', $album->id)->count());
    }

    public function test_anak_tidak_boleh_mengunggah(): void
    {
        $child = $this->actingMember('child', 'Anak');

        $this->actingAs($child)->post('/gallery', ['files' => [$this->fake('a.jpg', $this->jpeg())]])->assertForbidden();
        $this->assertSame(0, MediaAsset::query()->count());
    }

    public function test_klasifikasi_tidak_dikenal_dan_terlalu_banyak_berkas_ditolak(): void
    {
        $this->actingAs($this->owner)->post('/gallery', ['files' => [$this->fake('a.jpg', $this->jpeg())], 'classification' => 'publik'])->assertSessionHasErrors('classification');
        $this->actingAs($this->owner)->post('/gallery', [])->assertSessionHasErrors();

        $many = array_map(fn ($i) => $this->fake("f{$i}.jpg", $this->jpeg()), range(1, 21));
        $this->actingAs($this->owner)->post('/gallery', ['files' => $many])->assertSessionHasErrors('files');
    }

    public function test_album_atau_aktivitas_rumah_tangga_lain_tidak_dapat_dipakai_saat_unggah(): void
    {
        $stranger = World::user('Asing');
        $otherHousehold = World::household($stranger);
        $foreignActivity = app(ActivityService::class)->create($stranger->id, $otherHousehold->id, ['title' => 'Milik Asing', 'starts_on' => '2026-12-01']);
        $foreignAlbum = app(AlbumService::class)->create($stranger->id, $otherHousehold->id, 'Asing', null);

        $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('a.jpg', $this->jpeg())], 'activity_id' => $foreignActivity->id])->assertNotFound();
        $this->actingAs($this->owner)->postJson('/gallery', ['files' => [$this->fake('b.jpg', $this->jpeg())], 'album_id' => $foreignAlbum->id])->assertNotFound();
        $this->assertSame(0, MediaAsset::query()->count());
    }

    public function test_provider_pemindai_bawaan_adalah_null_scanner_dan_clamav_dapat_dipilih(): void
    {
        $this->assertInstanceOf(NullScanner::class, app(MalwareScanner::class));

        config(['media.scanner' => 'clamav']);
        $this->assertInstanceOf(ClamAvScanner::class, app()->make(MalwareScanner::class));
    }
}
