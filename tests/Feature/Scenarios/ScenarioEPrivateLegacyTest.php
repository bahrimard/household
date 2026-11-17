<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Models\Household;
use App\Modules\Identity\Models\User;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Modules\Legacy\Models\Will;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Legacy\Fakes\FakeNotifier;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * PRD §19.4 Skenario E lewat HTTP: dokumen + wasiat pribadi → kontak darurat → permintaan → masa tunggu → akses baca
 * sementara → kedaluwarsa; semuanya di audit. Pemilik/admin rumah tangga TIDAK dapat membuka dokumen, wasiat, atau catatan
 * privat anggota lain, dan tidak dapat menemukan keberadaannya.
 */
final class ScenarioEPrivateLegacyTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private const SECRET = 'ISI-RAHASIA-WASIAT-ZXQ';

    private User $ayah;

    private User $ibuOwner;

    private User $admin;

    private User $kakak;

    private Household $household;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->app->instance(Notifier::class, new FakeNotifier);
        $this->ayah = World::user('Ayah Pewaris');
        $this->household = World::household($this->ayah);
        $this->ibuOwner = World::member($this->household, $this->ayah, 'owner', 'Ibu Co-Owner');
        $this->admin = World::member($this->household, $this->ayah, 'admin', 'Admin Rumah');
        $this->kakak = World::user('Kakak Kontak', 'kakak.kontak@example.test');
        World::household($this->kakak, ['name' => 'Rumah Kakak']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('wasiat-ayah.pdf', "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\n% ".self::SECRET."\n%%EOF\n");
    }

    public function test_skenario_e_warisan_pribadi_akses_darurat_terkendali(): void
    {
        $h = $this->household->id;
        Carbon::setTestNow('2026-03-01 08:00:00');

        // 1. Ayah mengunggah dokumen pribadi (legacy_shareable) dan membuat wasiat pribadi, serta catatan rahasia.
        $this->actingAs($this->ayah)->post('/documents', [
            'title' => 'Wasiat Tertulis Ayah', 'category' => 'legacy', 'classification' => 'highly_sensitive', 'personal' => '1', 'legacy_shareable' => '1', 'file' => $this->pdf(),
        ])->assertSessionHasNoErrors();
        $doc = Document::query()->where('title', 'Wasiat Tertulis Ayah')->firstOrFail();
        $version = DocumentVersion::query()->where('document_id', $doc->id)->firstOrFail();
        $this->post('/will', ['title' => 'Wasiat Ayah', 'content' => self::SECRET.' semua harta untuk anak-anak', 'personal' => '1', 'legacy_shareable' => '1',
            'beneficiaries' => [['name' => 'Anak Sulung', 'share_percent' => '50']]])->assertSessionHasNoErrors();
        $will = Will::query()->where('title', 'Wasiat Ayah')->firstOrFail();
        $this->post('/will/'.$will->id.'/activate')->assertSessionHasNoErrors();
        $this->post('/notes', ['title' => 'Catatan Rahasia Ayah', 'body' => 'PIN brankas '.self::SECRET, 'classification' => 'highly_sensitive', 'personal' => '1'])->assertSessionHasNoErrors();
        $noteId = (string) DB::table('private_notes')->where('created_by_user_id', $this->ayah->id)->value('id');

        // Isi berkas tidak tersimpan polos di disk dan di basis data.
        foreach (Storage::disk('local')->allFiles() as $file) {
            $this->assertStringNotContainsString(self::SECRET, (string) Storage::disk('local')->get($file));
        }
        $this->assertStringNotContainsString(self::SECRET, (string) DB::table('will_versions')->value('content'));

        // 2. Pemilik lain (Ibu, peran owner) dan admin rumah tangga TIDAK dapat menemukan atau membuka apa pun.
        foreach ([$this->ibuOwner, $this->admin] as $intruder) {
            $this->forgetAuth();
            $this->actingAs($intruder);
            $this->get('/documents')->assertOk()->assertDontSee('Wasiat Tertulis Ayah');
            $this->get('/documents/'.$doc->id)->assertNotFound();
            $this->get('/documents/'.$doc->id.'/versions/'.$version->id.'/download')->assertNotFound();
            $this->delete('/documents/'.$doc->id)->assertNotFound();
            $this->get('/will')->assertOk()->assertDontSee('Wasiat Ayah');
            $this->get('/will/'.$will->id)->assertNotFound();
            $this->post('/will/'.$will->id.'/revoke')->assertNotFound();
            $this->get('/notes')->assertOk()->assertDontSee('Catatan Rahasia Ayah');
            $this->get('/notes/'.$noteId)->assertNotFound();
            $this->get('/legacy/archive')->assertOk()->assertDontSee('Wasiat Ayah')->assertDontSee('Wasiat Tertulis Ayah');
        }
        $this->assertDatabaseHas('audit_logs', ['action' => 'will.access_denied']);

        // 3. Ayah menunjuk Kakak sebagai kontak darurat (masa tunggu 3 hari, akses 14 hari).
        $this->forgetAuth();
        $this->actingAs($this->ayah)->post('/legacy/contacts', [
            'email' => 'kakak.kontak@example.test', 'role' => 'emergency', 'activation_policy' => 'auto_after_wait', 'waiting_period_days' => 3, 'access_days' => 14, 'scope' => 'all',
        ])->assertSessionHasNoErrors();
        $contactId = (string) DB::table('legacy_contacts')->where('owner_user_id', $this->ayah->id)->value('id');

        // 4. Kakak mengajukan akses darurat; sebelum masa tunggu berakhir ia tidak mendapat akses apa pun.
        $this->forgetAuth();
        $this->actingAs($this->kakak)->post('/legacy/requests', ['contact_id' => $contactId, 'reason' => 'Ayah dirawat intensif dan tidak sadarkan diri'])->assertSessionHasNoErrors();
        $this->assertSame('pending', EmergencyAccessRequest::query()->firstOrFail()->status);
        $this->get('/documents/'.$doc->id)->assertNotFound();
        $this->get('/documents/'.$doc->id.'/versions/'.$version->id.'/download')->assertNotFound();
        $this->get('/will/'.$will->id)->assertNotFound();
        // Pemrosesan terjadwal sebelum waktunya tidak menyetujui.
        Carbon::setTestNow('2026-03-03 07:00:00');
        Artisan::call('legacy:process-emergency-requests');
        $this->assertSame('pending', EmergencyAccessRequest::query()->firstOrFail()->status);
        $this->get('/documents/'.$doc->id)->assertNotFound();

        // 5. Masa tunggu habis tanpa penolakan: disetujui otomatis → akses BACA sementara.
        Carbon::setTestNow('2026-03-04 09:00:00');
        Artisan::call('legacy:process-emergency-requests');
        $this->assertSame('approved', EmergencyAccessRequest::query()->firstOrFail()->status);
        $this->get('/documents/'.$doc->id)->assertOk()->assertSee('Wasiat Tertulis Ayah');
        $download = $this->get('/documents/'.$doc->id.'/versions/'.$version->id.'/download')->assertOk();
        $this->assertStringContainsString(self::SECRET, $download->streamedContent());
        $this->get('/will/'.$will->id)->assertOk()->assertSee(self::SECRET);
        // Hanya baca: tidak dapat menghapus, memberi versi, mencabut, atau membagikan lagi; catatan privat tetap tertutup.
        $this->assertContains($this->delete('/documents/'.$doc->id)->getStatusCode(), [403, 404]);
        $this->assertContains($this->post('/will/'.$will->id.'/revoke')->getStatusCode(), [403, 404]);
        $this->assertContains($this->post('/documents/'.$doc->id.'/shares', ['user_id' => $this->ibuOwner->id])->getStatusCode(), [403, 404]);
        $this->get('/notes/'.$noteId)->assertNotFound();
        $this->assertNotNull(Document::query()->find($doc->id));
        $this->assertSame('active', Will::query()->findOrFail($will->id)->status);
        // Ibu (owner rumah tangga) tetap tidak mendapat akses karena Kakak punya akses.
        $this->forgetAuth();
        $this->actingAs($this->ibuOwner)->get('/documents/'.$doc->id)->assertNotFound();
        // Pemilik melihat jejak lengkap.
        $this->forgetAuth();
        $this->actingAs($this->ayah)->get('/legacy/trail')->assertOk()->assertSee('Disetujui otomatis')->assertSee('Dokumen dibuka')->assertSee('Wasiat dibuka');

        // 6. Setelah 14 hari akses berakhir dan ditutup otomatis.
        Carbon::setTestNow('2026-03-19 09:00:00');
        Artisan::call('legacy:process-emergency-requests');
        $this->assertSame('expired', EmergencyAccessRequest::query()->firstOrFail()->status);
        $this->forgetAuth();
        $this->actingAs($this->kakak)->get('/documents/'.$doc->id)->assertNotFound();
        $this->get('/will/'.$will->id)->assertNotFound();

        // 7. Semua langkah tercatat di audit (tanpa isi alasan/dokumen/catatan di metadata).
        $actions = DB::table('audit_logs')->pluck('action')->all();
        foreach (['legacy.contact_designated', 'legacy.emergency_requested', 'legacy.emergency_auto_approved', 'legacy.emergency_expired'] as $expected) {
            $this->assertContains($expected, $actions);
        }
        $this->assertGreaterThanOrEqual(1, DB::table('file_access_logs')->where('file_id', $version->id)->orWhere('file_id', $doc->id)->count());
        $dump = json_encode(DB::table('audit_logs')->get()->all(), JSON_THROW_ON_ERROR).json_encode(DB::table('emergency_access_events')->get()->all(), JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString(self::SECRET, $dump);
        $this->assertStringNotContainsString('dirawat intensif', $dump);
        $this->assertStringNotContainsString('PIN brankas', $dump);
        $this->assertStringNotContainsString('Anak Sulung', $dump);
        $this->assertNotNull($h);
    }

    public function test_pemilik_menolak_permintaan_selama_masa_tunggu_dan_akses_tidak_pernah_diberikan(): void
    {
        Carbon::setTestNow('2026-03-01 08:00:00');
        $this->actingAs($this->ayah)->post('/documents', ['title' => 'Akta Rahasia', 'category' => 'legal', 'personal' => '1', 'legacy_shareable' => '1', 'file' => $this->pdf()])->assertSessionHasNoErrors();
        $doc = Document::query()->firstOrFail();
        $this->post('/legacy/contacts', ['email' => 'kakak.kontak@example.test', 'role' => 'trustee', 'activation_policy' => 'auto_after_wait', 'waiting_period_days' => 2, 'access_days' => 7, 'scope' => 'documents'])->assertSessionHasNoErrors();
        $contactId = (string) DB::table('legacy_contacts')->value('id');

        $this->forgetAuth();
        $this->actingAs($this->kakak)->post('/legacy/requests', ['contact_id' => $contactId, 'reason' => 'Mohon akses dokumen karena keadaan darurat'])->assertSessionHasNoErrors();
        $requestId = (string) EmergencyAccessRequest::query()->value('id');
        // Pemohon tidak dapat menyetujui permintaannya sendiri.
        $this->post('/legacy/requests/'.$requestId.'/approve')->assertStatus(403);
        $this->forgetAuth();
        // Orang lain (Ibu) tidak dapat menolak/menyetujui permintaan milik Ayah.
        $this->actingAs($this->ibuOwner)->post('/legacy/requests/'.$requestId.'/deny')->assertStatus(403);
        $this->forgetAuth();
        $this->actingAs($this->ayah)->post('/legacy/requests/'.$requestId.'/deny')->assertSessionHasNoErrors();
        Carbon::setTestNow('2026-03-10 08:00:00');
        Artisan::call('legacy:process-emergency-requests');
        $this->assertSame('denied', EmergencyAccessRequest::query()->firstOrFail()->status);
        $this->forgetAuth();
        $this->actingAs($this->kakak)->get('/documents/'.$doc->id)->assertNotFound();
    }
}
