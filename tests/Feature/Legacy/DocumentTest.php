<?php

declare(strict_types=1);

namespace Tests\Feature\Legacy;

use App\Modules\Family\Models\HouseholdMember;
use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Legacy\Application\LegacyListeners;
use App\Modules\Legacy\Infrastructure\DocumentSearchProvider;
use App\Modules\Legacy\Infrastructure\LegacyDataExporter;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Shared\Domain\DomainRuleViolation;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\Support\World;

final class DocumentTest extends LegacyTestCase
{
    private function rawFile(DocumentVersion $version): string
    {
        return (string) Storage::disk('local')->get($version->storage_path);
    }

    private function currentVersion(Document $document): DocumentVersion
    {
        return DocumentVersion::query()->findOrFail($document->current_version_id);
    }

    public function test_unggah_dokumen_lewat_web_membuat_dokumen_dan_versi_pertama(): void
    {
        $this->login($this->owner)->post('/documents', [
            'title' => 'Sertifikat Tanah', 'category' => 'legal', 'classification' => 'highly_sensitive',
            'file' => $this->pdf('sertifikat.pdf'), 'legacy_shareable' => '1',
        ])->assertRedirect();

        $document = Document::query()->firstOrFail();
        $this->assertSame('Sertifikat Tanah', $document->title);
        $this->assertTrue($document->legacy_shareable);
        $version = $this->currentVersion($document);
        $this->assertSame(1, $version->version_number);
        $this->assertSame('application/pdf', $version->mime);
        $this->assertSame('sertifikat.pdf', $version->original_name);
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'document.created')->count());
    }

    public function test_berkas_terenkripsi_di_disk_dan_nama_asli_terenkripsi_di_database(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);
        $raw = $this->rawFile($version);

        $this->assertNotSame('', $raw);
        $this->assertStringNotContainsString('ISI-RAHASIA-AKTA', $raw);
        $this->assertStringNotContainsString('%PDF', $raw);
        $this->assertStringEndsWith('.enc', $version->storage_path);
        $this->assertStringNotContainsString('akta', $version->storage_path);

        $rawName = (string) DB::table('document_versions')->where('id', $version->id)->value('original_name');
        $this->assertStringNotContainsString('akta.pdf', $rawName);
        $this->assertSame(64, strlen($version->sha256));
    }

    public function test_pemilik_mengunduh_isi_asli_dan_unduhan_tercatat(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);

        $response = $this->login($this->owner)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertOk();
        $this->assertStringContainsString('ISI-RAHASIA-AKTA', $response->streamedContent());
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
        $this->assertStringContainsString('akta.pdf', (string) $response->headers->get('Content-Disposition'));

        $log = DB::table('file_access_logs')->where('file_id', $version->id)->where('action', 'download')->first();
        $this->assertNotNull($log);
        $this->assertSame($this->owner->id, $log->user_id);
    }

    public function test_berkas_besar_multi_potongan_utuh_dan_hash_cocok(): void
    {
        $body = '';
        for ($i = 0; $i < 60000; $i++) {
            $body .= "baris-{$i}-".md5((string) $i)."\n";   // sekitar 2,5 MB
        }
        $this->assertGreaterThan(2 * 1024 * 1024, strlen($body));
        $document = $this->makeDocument(file: UploadedFile::fake()->createWithContent('besar.txt', $body));
        $version = $this->currentVersion($document);

        $this->assertGreaterThanOrEqual(3, $version->chunk_count);
        $this->assertSame(hash('sha256', $body), $version->sha256);
        $this->assertSame(strlen($body), $version->size_bytes);

        $response = $this->login($this->owner)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertOk();
        $this->assertSame(hash('sha256', $body), hash('sha256', $response->streamedContent()));
    }

    public function test_versi_baru_menjaga_riwayat_dan_versi_lama_tetap_dapat_diunduh(): void
    {
        $document = $this->makeDocument();
        $v1 = $this->currentVersion($document);

        $this->login($this->owner)->post("/documents/{$document->id}/versions", [
            'file' => $this->pdf('akta-revisi.pdf', 'ISI-REVISI'), 'change_note' => 'koreksi nama',
        ])->assertRedirect();

        $document->refresh();
        $v2 = $this->currentVersion($document);
        $this->assertSame(2, $v2->version_number);
        $this->assertNotSame($v1->id, $v2->id);
        $this->assertSame('koreksi nama', $v2->change_note);

        $old = $this->login($this->owner)->get("/documents/{$document->id}/versions/{$v1->id}/download")->assertOk();
        $this->assertStringContainsString('ISI-RAHASIA-AKTA', $old->streamedContent());
        $this->login($this->owner)->get("/documents/{$document->id}")->assertOk()->assertSee('v1')->assertSee('v2')->assertSee('koreksi nama');
    }

    public function test_versi_dokumen_imutable_update_dan_delete_ditolak_database(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);

        try {
            DB::table('document_versions')->where('id', $version->id)->update(['change_note' => 'diubah']);
            $this->fail('UPDATE harus ditolak');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }

        $this->expectException(QueryException::class);
        DB::table('document_versions')->where('id', $version->id)->delete();
    }

    public function test_mime_palsu_ditolak_dan_tidak_ada_berkas_tersimpan(): void
    {
        $fakes = [
            UploadedFile::fake()->createWithContent('ijazah.pdf', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('foto.png', "<?php system(\$_GET['c']); ?>"),
            UploadedFile::fake()->createWithContent('catatan.pdf', 'hanya teks biasa'),       // teks menyamar jadi PDF
            UploadedFile::fake()->createWithContent('arsip.docx', 'bukan zip sungguhan'),
            UploadedFile::fake()->createWithContent('program.exe', "MZ\x90\x00\x03\x00\x00\x00"),
        ];

        foreach ($fakes as $fake) {
            $this->login($this->owner)->post('/documents', ['title' => 'Palsu', 'category' => 'legal', 'file' => $fake])
                ->assertSessionHasErrors('file');
        }

        $this->assertSame(0, Document::withTrashed()->count());
        $this->assertSame(0, DocumentVersion::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_ekstensi_tidak_cocok_dengan_isi_ditolak(): void
    {
        $this->login($this->owner)->post('/documents', [
            'title' => 'PDF bernama jpg', 'category' => 'legal', 'file' => $this->pdf('akta.jpg'),
        ])->assertSessionHasErrors('file');
        $this->assertSame(0, Document::query()->count());
    }

    public function test_berkas_kosong_dan_lebih_dari_20_mb_ditolak(): void
    {
        $this->login($this->owner)->post('/documents', [
            'title' => 'Kosong', 'category' => 'legal', 'file' => UploadedFile::fake()->createWithContent('kosong.txt', ''),
        ])->assertSessionHasErrors('file');

        $big = UploadedFile::fake()->createWithContent('besar.txt', str_repeat('a', 21 * 1024 * 1024));
        $this->login($this->owner)->post('/documents', ['title' => 'Besar', 'category' => 'legal', 'file' => $big])->assertSessionHasErrors('file');
        $this->assertSame(0, Document::query()->count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_dokumen_docx_asli_diterima(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'docx');
        $zip = new \ZipArchive;
        $zip->open((string) $path, \ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types/>');
        $zip->addFromString('word/document.xml', '<w:document/>');
        $zip->close();

        $file = UploadedFile::fake()->createWithContent('surat.docx', (string) file_get_contents((string) $path));
        $document = $this->makeDocument(file: $file);
        unlink((string) $path);

        $this->assertSame('application/vnd.openxmlformats-officedocument.wordprocessingml.document', $this->currentVersion($document)->mime);
    }

    public function test_unduh_tanpa_izin_ditolak_dan_tercatat(): void
    {
        $document = $this->makeDocument($this->member);   // sangat sensitif milik anggota
        $version = $this->currentVersion($document);

        foreach ([$this->owner, $this->admin] as $intruder) {
            $this->login($intruder)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertNotFound();
        }

        $this->assertSame(2, DB::table('file_access_logs')->where('file_id', $version->id)->where('action', 'download_denied')->count());
        $this->assertSame(2, DB::table('audit_logs')->where('action', 'document.download_denied')->count());
        $this->assertSame(0, DB::table('file_access_logs')->where('file_id', $version->id)->where('action', 'download')->count());
    }

    public function test_dokumen_sangat_sensitif_tidak_terlihat_di_daftar_detail_atau_pencarian(): void
    {
        $document = $this->makeDocument($this->member, ['title' => 'Rekam Medis Rahasia']);

        $this->login($this->owner)->get('/documents')->assertOk()->assertDontSee('Rekam Medis Rahasia');
        $this->login($this->admin)->get("/documents/{$document->id}")->assertNotFound();
        $this->login($this->member)->get('/documents')->assertOk()->assertSee('Rekam Medis Rahasia');

        $search = app(DocumentSearchProvider::class);
        $this->assertSame([], $search->search($this->owner->id, $this->household->id, 'Rekam'));
        $this->assertCount(1, $search->search($this->member->id, $this->household->id, 'rekam'));
        $this->assertSame('Rekam Medis Rahasia', $search->search($this->member->id, $this->household->id, 'Rekam')[0]->title);
        $this->assertSame([], $search->search($this->member->id, $this->household->id, 'ISI-RAHASIA-AKTA'), 'isi berkas tidak diindeks');
    }

    public function test_idor_lintas_rumah_tangga_ditolak(): void
    {
        $document = $this->makeDocument(null, ['classification' => 'shared']);
        $version = $this->currentVersion($document);
        $stranger = World::user('Orang Asing');
        World::household($stranger, ['name' => 'Rumah Asing']);

        $this->login($stranger)->get("/documents/{$document->id}")->assertNotFound();
        $this->login($stranger)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertNotFound();
        $this->login($stranger)->put("/documents/{$document->id}", ['title' => 'x', 'category' => 'legal'])->assertNotFound();
        $this->login($stranger)->delete("/documents/{$document->id}")->assertNotFound();
        $this->login($stranger)->post("/documents/{$document->id}/versions", ['file' => $this->pdf()])->assertNotFound();
        $this->login($stranger)->get('/documents')->assertOk()->assertDontSee('Akta Kelahiran');
        $this->assertSame('Akta Kelahiran', Document::query()->find($document->id)->title);
    }

    public function test_pemilik_dua_rumah_tangga_harus_berpindah_rumah_tangga_untuk_membuka(): void
    {
        $document = $this->makeDocument(null, ['classification' => 'shared']);
        $other = World::user('Pemilik Rumah Dua');
        $h2 = World::household($other, ['name' => 'Rumah Dua']);
        HouseholdMember::query()->create([
            'household_id' => $h2->id, 'person_id' => World::personId($this->member), 'role_id' => DB::table('roles')->where('key', 'member')->value('id'),
        ]);

        // Anggota bersama di H1 tetapi rumah tangga aktif H2: tertolak sampai berpindah.
        $this->login($this->member)->withSession(['household_id' => $h2->id])->get("/documents/{$document->id}")->assertNotFound();
        $this->login($this->member)->withSession(['household_id' => $this->household->id])->get("/documents/{$document->id}")->assertOk();
    }

    public function test_dokumen_bersama_rumah_tangga_terlihat_anggota_tetapi_hanya_pengelola_yang_mengubah(): void
    {
        $document = $this->makeDocument(null, ['classification' => 'shared', 'title' => 'Polis Asuransi']);
        $version = $this->currentVersion($document);
        $child = World::member($this->household, $this->owner, 'child', 'Anak Rumah');

        foreach ([$this->member, $this->admin, $child] as $viewer) {
            $this->login($viewer)->get("/documents/{$document->id}")->assertOk()->assertSee('Polis Asuransi');
            $this->login($viewer)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertOk();
        }

        // anggota biasa tidak boleh mengunggah versi baru atas dokumen orang lain; admin (documents.manage) boleh
        $this->login($this->member)->post("/documents/{$document->id}/versions", ['file' => $this->pdf()])->assertForbidden();
        $this->login($this->admin)->post("/documents/{$document->id}/versions", ['file' => $this->pdf('v2.pdf', 'V2')])->assertRedirect();
        $this->assertSame(2, DocumentVersion::query()->where('document_id', $document->id)->count());

        // anak tidak boleh mengunggah dokumen baru (tanpa documents.upload)
        $this->login($child)->post('/documents', ['title' => 'x', 'category' => 'other', 'classification' => 'shared', 'file' => $this->pdf()])->assertForbidden();
        // dan hanya pemilik yang boleh membagikan
        $this->login($this->admin)->post("/documents/{$document->id}/shares", ['user_id' => $this->member->id])->assertForbidden();
    }

    public function test_berbagi_sementara_penerima_dapat_mengunduh_lalu_kedaluwarsa(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);

        $this->login($this->owner)->post("/documents/{$document->id}/shares", ['user_id' => $this->member->id, 'days' => 2])->assertRedirect();
        $this->assertCount(1, $this->notifier->ofType('documents.shared'));

        $this->login($this->member)->get("/documents/{$document->id}")->assertOk()->assertSee('hanya baca');
        $this->login($this->member)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertOk();
        $this->login($this->member)->get('/documents')->assertOk()->assertSee('Akta Kelahiran');

        // penerima tidak boleh mengubah/menghapus/membagikan ulang
        $this->login($this->member)->delete("/documents/{$document->id}")->assertForbidden();
        $this->login($this->member)->post("/documents/{$document->id}/shares", ['user_id' => $this->admin->id])->assertForbidden();
        $this->login($this->member)->post("/documents/{$document->id}/versions", ['file' => $this->pdf()])->assertForbidden();

        $this->travel(3)->days();
        $this->login($this->member)->get("/documents/{$document->id}/versions/{$version->id}/download")->assertNotFound();
    }

    public function test_berbagi_dapat_dicabut_dan_hanya_milik_dokumen_itu(): void
    {
        $a = $this->makeDocument();
        $b = $this->makeDocument(null, ['title' => 'Dokumen B']);
        $this->service()->share($a, $this->owner->id, $this->member->id, new DateTimeImmutable('+2 days'));
        $this->service()->share($b, $this->owner->id, $this->member->id, new DateTimeImmutable('+2 days'));
        $policyA = (string) DB::table('data_sharing_policies')->where('resource_id', $a->id)->value('id');

        // mencabut lewat dokumen lain tidak berlaku
        $this->login($this->owner)->delete("/documents/{$b->id}/shares/{$policyA}")->assertStatus(302)->assertSessionHasErrors();
        $this->assertNull(DB::table('data_sharing_policies')->where('id', $policyA)->value('revoked_at'));

        $this->login($this->owner)->delete("/documents/{$a->id}/shares/{$policyA}")->assertRedirect();
        $versionA = $this->currentVersion($a);
        $this->login($this->member)->get("/documents/{$a->id}/versions/{$versionA->id}/download")->assertNotFound();
        $this->login($this->member)->get("/documents/{$b->id}")->assertOk();
    }

    public function test_aturan_berbagi_penerima_dan_masa_berlaku(): void
    {
        $document = $this->makeDocument();
        $outsider = World::user('Tak Sehunian');

        foreach ([
            fn () => $this->service()->share($document, $this->owner->id, $this->member->id, new DateTimeImmutable('+1 minute')),
            fn () => $this->service()->share($document, $this->owner->id, $this->member->id, new DateTimeImmutable('+400 days')),
            fn () => $this->service()->share($document, $this->owner->id, $outsider->id, new DateTimeImmutable('+2 days')),
            fn () => $this->service()->share($document, $this->owner->id, $this->owner->id, new DateTimeImmutable('+2 days')),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, DB::table('data_sharing_policies')->count());
    }

    public function test_dokumen_tanpa_rumah_tangga_harus_pribadi(): void
    {
        $this->login($this->owner)->post('/documents', [
            'title' => 'Pribadi', 'category' => 'identity', 'classification' => 'shared', 'personal' => '1', 'file' => $this->pdf(),
        ])->assertSessionHasErrors('classification');

        $this->login($this->owner)->post('/documents', [
            'title' => 'Pribadi', 'category' => 'identity', 'classification' => 'private', 'personal' => '1', 'file' => $this->pdf(),
        ])->assertRedirect();
        $this->assertNull(Document::query()->firstOrFail()->household_id);
    }

    public function test_ubah_pengaturan_dokumen_dan_klasifikasi(): void
    {
        $document = $this->makeDocument();
        $this->login($this->owner)->put("/documents/{$document->id}", [
            'title' => 'Akta (baru)', 'category' => 'legal', 'classification' => 'shared', 'legacy_shareable' => '1',
        ])->assertRedirect();

        $document->refresh();
        $this->assertSame('Akta (baru)', $document->title);
        $this->assertSame('shared', $document->classification);
        $this->assertTrue($document->legacy_shareable);
        $this->login($this->member)->get("/documents/{$document->id}")->assertOk();

        $this->login($this->owner)->put("/documents/{$document->id}", ['title' => 'x', 'category' => 'sembarang'])->assertSessionHasErrors('category');
    }

    public function test_hapus_dokumen_menghapus_berkas_mencabut_berbagi_dan_menyembunyikan(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);
        $this->service()->share($document, $this->owner->id, $this->member->id, new DateTimeImmutable('+2 days'));

        $this->login($this->owner)->delete("/documents/{$document->id}")->assertRedirect(route('documents.index'));

        $this->assertFalse(Storage::disk('local')->exists($version->storage_path));
        $this->assertNotNull(DB::table('documents')->where('id', $document->id)->value('deleted_at'));
        $this->assertNotNull(DB::table('data_sharing_policies')->where('resource_id', $document->id)->value('revoked_at'));
        $this->assertSame(1, DocumentVersion::query()->where('document_id', $document->id)->count(), 'baris versi imutable dipertahankan');
        $this->login($this->owner)->get("/documents/{$document->id}")->assertNotFound();
    }

    public function test_berkas_terpotong_atau_diubah_terdeteksi_saat_dibaca(): void
    {
        $body = str_repeat('0123456789abcdef', 200000);   // 3,2 MB: 4 potongan
        $document = $this->makeDocument(file: UploadedFile::fake()->createWithContent('besar.txt', $body));
        $version = $this->currentVersion($document);
        $lines = array_values(array_filter(explode("\n", $this->rawFile($version))));
        $this->assertGreaterThanOrEqual(3, count($lines));

        // dipotong
        Storage::disk('local')->put($version->storage_path, implode("\n", array_slice($lines, 0, -1))."\n");
        try {
            foreach ($this->service()->contents($version) as $_) {
            }
            $this->fail('pemotongan harus terdeteksi');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('tidak lengkap', $e->getMessage());
        }

        // urutan potongan ditukar
        $swapped = $lines;
        [$swapped[0], $swapped[1]] = [$swapped[1], $swapped[0]];
        Storage::disk('local')->put($version->storage_path, implode("\n", $swapped)."\n");
        $this->expectException(RuntimeException::class);
        foreach ($this->service()->contents($version) as $_) {
        }
    }

    public function test_potongan_yang_dirusak_ditolak_mac(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);
        Storage::disk('local')->put($version->storage_path, "bukan-ciphertext-valid\n");

        $this->expectException(RuntimeException::class);
        foreach ($this->service()->contents($version) as $_) {
        }
    }

    public function test_layanan_menolak_pihak_tanpa_izin_walau_dipanggil_langsung(): void
    {
        $document = $this->makeDocument();
        $version = $this->currentVersion($document);

        $this->expectException(AuthorizationException::class);
        $this->service()->openVersion($this->admin->id, $document, $version->id);
    }

    public function test_eksporter_hanya_metadata_dan_anonimisasi_membersihkan(): void
    {
        $document = $this->makeDocument(null, ['legacy_shareable' => true]);
        $version = $this->currentVersion($document);

        $export = app(LegacyDataExporter::class)->export($this->owner->id);
        $this->assertSame('Akta Kelahiran', $export['documents'][0]->title);
        $this->assertStringNotContainsString('ISI-RAHASIA-AKTA', json_encode($export));
        $this->assertStringNotContainsString($version->storage_path, json_encode($export));

        app(LegacyListeners::class)->onUserAnonymized(new UserAnonymized($this->owner->id));
        $this->assertFalse(Storage::disk('local')->exists($version->storage_path));
        $this->assertNotNull(DB::table('documents')->where('id', $document->id)->value('deleted_at'));
    }

    public function test_halaman_daftar_dokumen_dan_form_unggah(): void
    {
        $this->login($this->owner)->get('/documents')->assertOk()->assertSee('Unggah dokumen');
        $this->login($this->owner)->get('/documents/create')->assertOk()->assertSee('Unggah dan enkripsi');
        $this->login($this->owner)->get('/documents/'.Str::uuid())->assertNotFound();
    }

    public function test_kategori_tampil_dengan_label_indonesia_bukan_slug_mentah(): void
    {
        $this->login($this->owner)->post('/documents', [
            'title' => 'Akta Nikah', 'category' => 'identity', 'classification' => 'shared', 'file' => $this->pdf('akta.pdf'),
            'legacy_shareable' => '1',
        ])->assertRedirect();
        $document = Document::query()->firstOrFail();

        $this->login($this->owner)->get('/documents')->assertOk()->assertSee('Identitas')->assertDontSee('>identity<', false);
        $this->login($this->owner)->get('/legacy/archive')->assertOk()->assertSee('Identitas')->assertDontSee('>identity<', false);
        $detail = $this->login($this->owner)->get('/documents/'.$document->id)->assertOk();
        $detail->assertSee('Identitas')->assertSee('Hukum')->assertDontSee('>identity<', false)->assertDontSee('>legal<', false);
    }
}
