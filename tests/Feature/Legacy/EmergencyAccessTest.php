<?php

declare(strict_types=1);

namespace Tests\Feature\Legacy;

use App\Modules\Identity\Events\UserAnonymized;
use App\Modules\Identity\Models\User;
use App\Modules\Legacy\Application\EmergencyAccessService;
use App\Modules\Legacy\Application\LegacyContactService;
use App\Modules\Legacy\Application\LegacyListeners;
use App\Modules\Legacy\Application\WillService;
use App\Modules\Legacy\Infrastructure\DocumentSearchProvider;
use App\Modules\Legacy\Infrastructure\PendingEmergencyWidget;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\DocumentVersion;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Modules\Legacy\Models\LegacyContact;
use App\Modules\Legacy\Models\Will;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\World;

/** Akses darurat dan Skenario E (PRD §19.4): warisan pribadi lewat alur akses terkendali. */
final class EmergencyAccessTest extends LegacyTestCase
{
    private User $contactUser;

    private Document $shareable;

    private Document $secret;

    private Will $will;

    protected function setUp(): void
    {
        parent::setUp();
        $this->contactUser = World::user('Kontak Darurat');
        World::household($this->contactUser, ['name' => 'Rumah Kontak']);

        $this->shareable = $this->makeDocument(null, ['title' => 'Surat Pesan Keluarga', 'category' => 'legacy', 'legacy_shareable' => true]);
        $this->secret = $this->makeDocument(null, ['title' => 'Catatan Pribadi Tertutup', 'category' => 'other']);

        $this->will = app(WillService::class)->create($this->owner->id, $this->household->id, 'Wasiat Aktif', ['content' => 'ISI-WASIAT-DARURAT'], true);
        app(WillService::class)->activate($this->will, $this->owner->id);
    }

    private function designate(string $policy = 'auto_after_wait', int $wait = 7, string $scope = 'all', int $accessDays = 30): LegacyContact
    {
        return app(LegacyContactService::class)->designate($this->owner->id, $this->contactUser->email, 'executor', $policy, $wait, $accessDays, $scope);
    }

    private function emergency(): EmergencyAccessService
    {
        return app(EmergencyAccessService::class);
    }

    private function request(LegacyContact $contact, ?string $scope = null): EmergencyAccessRequest
    {
        return $this->emergency()->request($this->contactUser->id, $contact->id, 'Pemilik meninggal dunia, saya pelaksana wasiat.', $scope);
    }

    private function process(): void
    {
        $this->artisan('legacy:process-emergency-requests')->assertSuccessful();
    }

    private function versionOf(Document $d): DocumentVersion
    {
        return DocumentVersion::query()->findOrFail($d->current_version_id);
    }

    private function canDownload(User $user, Document $d): bool
    {
        $status = $this->login($user)->get("/documents/{$d->id}/versions/{$d->current_version_id}/download")->getStatusCode();

        return $status === 200;
    }

    private function eventNames(EmergencyAccessRequest $r): array
    {
        return DB::table('emergency_access_events')->where('request_id', $r->id)->orderBy('created_at')->orderBy('id')->pluck('event')->all();
    }

    // ---- Penunjukan ----

    public function test_pemilik_menunjuk_kontak_lewat_email_dan_kontak_diberi_tahu(): void
    {
        $this->login($this->owner)->post('/legacy/contacts', [
            'email' => $this->contactUser->email, 'role' => 'executor', 'activation_policy' => 'auto_after_wait',
            'waiting_period_days' => 7, 'access_days' => 30, 'scope' => 'all',
        ])->assertRedirect();

        $contact = LegacyContact::query()->firstOrFail();
        $this->assertSame($this->contactUser->id, $contact->contact_user_id);
        $this->assertSame(World::personId($this->owner), $contact->owner_person_id);
        $this->assertCount(1, $this->notifier->ofType('legacy.contact_designated'));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.contact_designated')->count());
        $this->login($this->owner)->get('/legacy')->assertOk()->assertSee('Kontak Darurat');
    }

    public function test_penunjukan_tidak_valid_ditolak(): void
    {
        $svc = app(LegacyContactService::class);
        foreach ([
            fn () => $svc->designate($this->owner->id, 'tidak-ada@example.test', 'executor'),
            fn () => $svc->designate($this->owner->id, $this->owner->email, 'executor'),
            fn () => $svc->designate($this->owner->id, $this->contactUser->email, 'raja'),
            fn () => $svc->designate($this->owner->id, $this->contactUser->email, 'executor', waitingPeriodDays: 0),
            fn () => $svc->designate($this->owner->id, $this->contactUser->email, 'executor', waitingPeriodDays: 91),
            fn () => $svc->designate($this->owner->id, $this->contactUser->email, 'executor', activationPolicy: 'langsung'),
        ] as $attempt) {
            try {
                $attempt();
                $this->fail('seharusnya ditolak');
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }

        $this->designate();
        $this->expectException(DomainRuleViolation::class);
        $this->designate();
    }

    // ---- Tidak ada akses sebelum disetujui ----

    public function test_tidak_ada_akses_sebelum_disetujui(): void
    {
        $contact = $this->designate();

        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable), 'ditunjuk saja belum memberi akses');

        $request = $this->request($contact);
        $this->assertSame('pending', $request->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable), 'permintaan menunggu belum memberi akses');
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertNotFound();
        $this->login($this->contactUser)->get('/documents')->assertOk()->assertDontSee('Surat Pesan Keluarga');
        $this->login($this->contactUser)->get('/legacy/archive')->assertOk()->assertDontSee('Surat Pesan Keluarga');
        $this->assertSame(0, DB::table('data_sharing_policies')->count());
    }

    public function test_permintaan_dicatat_pemilik_diberi_tahu_dan_masa_tunggu_dihitung(): void
    {
        $contact = $this->designate(wait: 10);
        $this->login($this->contactUser)->post('/legacy/requests', ['contact_id' => $contact->id, 'reason' => 'Pemilik sakit parah, perlu akses dokumen.'])->assertRedirect();

        $request = EmergencyAccessRequest::query()->firstOrFail();
        $this->assertSame('pending', $request->status);
        $this->assertSame($this->contactUser->id, $request->requester_user_id);
        $this->assertEqualsWithDelta(now()->addDays(10)->timestamp, $request->wait_until->timestamp, 5);
        $this->assertStringNotContainsString('sakit parah', (string) DB::table('emergency_access_requests')->value('reason'), 'alasan terenkripsi');

        $sent = $this->notifier->ofType('legacy.emergency_requested');
        $this->assertCount(1, $sent);
        $this->assertSame($this->owner->id, $sent[0]['user']);
        $this->assertStringNotContainsString('sakit parah', json_encode($sent), 'notifikasi tanpa alasan');
        $this->assertSame(['requested', 'owner_notified'], $this->eventNames($request));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.emergency_requested')->count());
    }

    public function test_user_lain_tidak_bisa_mengajukan_atas_nama_kontak(): void
    {
        $contact = $this->designate();
        $impostor = World::user('Penyusup');
        World::household($impostor, ['name' => 'Rumah Penyusup']);

        $this->login($impostor)->post('/legacy/requests', ['contact_id' => $contact->id, 'reason' => 'Saya sebenarnya kontak darurat.'])->assertForbidden();
        $this->login($this->owner)->post('/legacy/requests', ['contact_id' => $contact->id, 'reason' => 'Pemilik meminta sendiri akses.'])->assertForbidden();
        $this->login($impostor)->post('/legacy/requests', ['contact_id' => (string) Str::uuid(), 'reason' => 'Kontak tidak ada sama sekali.'])->assertForbidden();

        $this->assertSame(0, EmergencyAccessRequest::query()->count());
        $this->assertSame(3, DB::table('audit_logs')->where('action', 'legacy.emergency_request_denied')->count());
    }

    public function test_alasan_wajib_dan_satu_permintaan_terbuka_per_penunjukan(): void
    {
        $contact = $this->designate();
        $this->login($this->contactUser)->post('/legacy/requests', ['contact_id' => $contact->id, 'reason' => 'singkat'])->assertSessionHasErrors('reason');

        $this->request($contact);
        $this->expectException(DomainRuleViolation::class);
        $this->request($contact);
    }

    // ---- Penolakan oleh pemilik ----

    public function test_pemilik_dapat_menolak_selama_masa_tunggu_dan_sistem_tidak_menyetujui(): void
    {
        $contact = $this->designate();
        $request = $this->request($contact);

        $this->login($this->owner)->get('/legacy')->assertOk()->assertSee('Kontak Darurat')->assertSee('Pemilik meninggal dunia');
        $this->login($this->owner)->post("/legacy/requests/{$request->id}/deny")->assertRedirect();
        $this->assertSame('denied', $request->refresh()->status);
        $this->assertCount(1, $this->notifier->ofType('legacy.emergency_denied'));

        $this->travel(30)->days();
        $this->process();

        $this->assertSame('denied', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
        $this->assertSame(0, DB::table('data_sharing_policies')->count());
        $this->assertContains('denied', $this->eventNames($request));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.emergency_denied')->count());
    }

    public function test_hanya_pemilik_yang_dapat_menolak_atau_menyetujui(): void
    {
        $contact = $this->designate();
        $request = $this->request($contact);

        $this->login($this->admin)->post("/legacy/requests/{$request->id}/deny")->assertForbidden();
        $this->login($this->contactUser)->post("/legacy/requests/{$request->id}/approve")->assertForbidden();
        $this->login($this->contactUser)->post("/legacy/requests/{$request->id}/deny")->assertForbidden();
        $this->assertSame('pending', $request->refresh()->status);
    }

    public function test_keputusan_tidak_dapat_diulang(): void
    {
        $request = $this->request($this->designate());
        $this->emergency()->deny($request->id, $this->owner->id);

        $this->expectException(DomainRuleViolation::class);
        $this->emergency()->deny($request->id, $this->owner->id);
    }

    // ---- Persetujuan otomatis ----

    public function test_belum_lewat_masa_tunggu_tidak_disetujui(): void
    {
        $request = $this->request($this->designate(wait: 7));
        $this->travel(6)->days();
        $this->process();

        $this->assertSame('pending', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
    }

    public function test_persetujuan_otomatis_setelah_masa_tunggu_memberi_akses_baca_sementara(): void
    {
        $request = $this->request($this->designate(wait: 7, accessDays: 30));
        $this->travel(8)->days();
        $this->process();

        $request->refresh();
        $this->assertSame('approved', $request->status);
        $this->assertSame('auto', $request->decision);
        $this->assertNull($request->decided_by_user_id);
        $this->assertEqualsWithDelta(now()->addDays(30)->timestamp, $request->access_expires_at->timestamp, 5);
        $this->assertCount(2, $request->granted, 'dokumen legacy_shareable + wasiat aktif');

        // akses baca: dokumen bertanda dan wasiat
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertOk()->assertSee('ISI-WASIAT-DARURAT');
        $this->login($this->contactUser)->get('/legacy/archive')->assertOk()->assertSee('Surat Pesan Keluarga')->assertSee('Wasiat Aktif');
        $this->login($this->contactUser)->get('/documents')->assertOk()->assertSee('Surat Pesan Keluarga')->assertDontSee('Catatan Pribadi Tertutup');

        // tidak ke dokumen yang tidak ditandai
        $this->assertFalse($this->canDownload($this->contactUser, $this->secret));
        $this->login($this->contactUser)->get("/documents/{$this->secret->id}")->assertNotFound();

        $this->assertCount(2, $this->notifier->ofType('legacy.emergency_approved'), 'pemohon dan pemilik diberi tahu');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.emergency_auto_approved')->count());
        $this->assertContains('auto_approved', $this->eventNames($request));
    }

    public function test_akses_darurat_hanya_baca(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->travel(2)->days();
        $this->process();
        $this->assertSame('approved', $request->refresh()->status);

        $this->login($this->contactUser)->delete("/documents/{$this->shareable->id}")->assertForbidden();
        $this->login($this->contactUser)->post("/documents/{$this->shareable->id}/versions", ['file' => $this->pdf()])->assertForbidden();
        $this->login($this->contactUser)->put("/documents/{$this->shareable->id}", ['title' => 'x', 'category' => 'legal'])->assertForbidden();
        $this->login($this->contactUser)->post("/documents/{$this->shareable->id}/shares", ['user_id' => $this->contactUser->id])->assertForbidden();
        $this->login($this->contactUser)->post("/will/{$this->will->id}/versions", ['content' => 'diubah kontak'])->assertForbidden();
        $this->login($this->contactUser)->post("/will/{$this->will->id}/revoke")->assertForbidden();
        $this->assertSame(1, DocumentVersion::query()->where('document_id', $this->shareable->id)->count());
        $this->assertSame('active', $this->will->refresh()->status);
    }

    public function test_akses_berakhir_otomatis_setelah_kedaluwarsa(): void
    {
        $request = $this->request($this->designate(wait: 1, accessDays: 5));
        $this->travel(2)->days();
        $this->process();
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));

        // kedaluwarsa berlaku langsung lewat Authorizer, bahkan sebelum perintah terjadwal berjalan
        $this->travel(6)->days();
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertNotFound();

        $this->process();
        $request->refresh();
        $this->assertSame('expired', $request->status);
        $this->assertSame(0, DB::table('data_sharing_policies')->whereNull('revoked_at')->count());
        $this->assertContains('expired', $this->eventNames($request));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.emergency_expired')->count());
    }

    public function test_cakupan_dokumen_saja_dan_wasiat_saja(): void
    {
        $docsOnly = $this->request($this->designate(wait: 1, scope: 'documents'));
        $this->travel(2)->days();
        $this->process();
        $this->assertSame(['document'], array_column($docsOnly->refresh()->granted, 'type'));
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertNotFound();

        $this->travel(40)->days();
        $this->process();   // akses berakhir
        app(LegacyContactService::class)->revoke($docsOnly->legacy_contact_id, $this->owner->id);

        $contact = $this->designate(wait: 1, scope: 'wills');
        $willsOnly = $this->request($contact);
        $this->travel(2)->days();
        $this->process();
        $this->assertSame(['will'], array_column($willsOnly->refresh()->granted, 'type'));
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertOk();
    }

    public function test_cakupan_permintaan_tidak_boleh_melebihi_penunjukan(): void
    {
        $contact = $this->designate(scope: 'documents');
        $this->expectException(DomainRuleViolation::class);
        $this->request($contact, 'all');
    }

    // ---- Persetujuan manual ----

    public function test_kebijakan_manual_tidak_menyetujui_otomatis_tetapi_pemilik_dapat_menyetujui(): void
    {
        $request = $this->request($this->designate(policy: 'manual_approval', wait: 1));
        $this->travel(10)->days();
        $this->process();
        $this->assertSame('pending', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));

        $this->login($this->owner)->post("/legacy/requests/{$request->id}/approve")->assertRedirect();
        $request->refresh();
        $this->assertSame('approved', $request->status);
        $this->assertSame('owner', $request->decision);
        $this->assertSame($this->owner->id, $request->decided_by_user_id);
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'legacy.emergency_approved')->count());
    }

    public function test_permintaan_manual_yang_tak_diputuskan_kedaluwarsa(): void
    {
        $request = $this->request($this->designate(policy: 'manual_approval', wait: 1));
        $this->travel(32)->days();
        $this->process();

        $this->assertSame('expired', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
    }

    public function test_pemilik_dapat_menyetujui_lebih_awal_pada_kebijakan_otomatis(): void
    {
        $request = $this->request($this->designate(wait: 30));
        $this->emergency()->approveByOwner($request->id, $this->owner->id);

        $this->assertSame('approved', $request->refresh()->status);
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));
    }

    // ---- Pembatalan & pencabutan ----

    public function test_pemohon_dapat_membatalkan_dan_orang_lain_tidak(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->login($this->owner)->post("/legacy/requests/{$request->id}/cancel")->assertForbidden();
        $this->login($this->contactUser)->post("/legacy/requests/{$request->id}/cancel")->assertRedirect();

        $this->assertSame('cancelled', $request->refresh()->status);
        $this->travel(5)->days();
        $this->process();
        $this->assertSame('cancelled', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
    }

    public function test_mencabut_penunjukan_menutup_permintaan_dan_mencabut_akses(): void
    {
        $contact = $this->designate(wait: 1);
        $request = $this->request($contact);
        $this->travel(2)->days();
        $this->process();
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));

        $this->login($this->owner)->delete("/legacy/contacts/{$contact->id}")->assertRedirect();
        $this->assertSame('cancelled', $request->refresh()->status);
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
        $this->assertSame(0, DB::table('data_sharing_policies')->whereNull('revoked_at')->count());

        $this->expectException(DomainRuleViolation::class);
        $this->request($contact);
    }

    public function test_pemilik_lain_tidak_bisa_mencabut_penunjukan_orang(): void
    {
        $contact = $this->designate();
        $this->expectException(AuthorizationException::class);
        app(LegacyContactService::class)->revoke($contact->id, $this->admin->id);
    }

    public function test_melepas_tanda_arsip_warisan_mencabut_akses_yang_berjalan(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->travel(2)->days();
        $this->process();
        $this->assertTrue($this->canDownload($this->contactUser, $this->shareable));

        $this->login($this->owner)->put("/documents/{$this->shareable->id}", ['title' => 'Surat Pesan Keluarga', 'category' => 'legacy', 'classification' => 'highly_sensitive'])->assertRedirect();
        $this->assertFalse($this->canDownload($this->contactUser, $this->shareable));
        $this->assertSame(['will'], array_column($request->refresh()->granted, 'type'));
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertOk();
    }

    public function test_dokumen_yang_ditandai_setelah_persetujuan_tidak_ikut_terbuka(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->travel(2)->days();
        $this->process();

        $this->login($this->owner)->put("/documents/{$this->secret->id}", ['title' => 'Catatan Pribadi Tertutup', 'category' => 'other', 'legacy_shareable' => '1'])->assertRedirect();
        $this->assertFalse($this->canDownload($this->contactUser, $this->secret), 'cakupan ditetapkan saat persetujuan');
        $this->assertSame('approved', $request->refresh()->status);
    }

    // ---- Jejak ----

    public function test_semua_langkah_terjejak_di_halaman_jejak_dan_audit(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->travel(2)->days();
        $this->process();
        $this->canDownload($this->contactUser, $this->shareable);
        $this->login($this->contactUser)->get("/will/{$this->will->id}")->assertOk();
        $this->travel(40)->days();
        $this->process();

        $this->assertSame(
            ['requested', 'owner_notified', 'auto_approved', 'document_released', 'will_released', 'expired'],
            $this->eventNames($request),
        );

        foreach (['Permintaan diajukan', 'Pemilik diberi tahu', 'Disetujui otomatis', 'Dokumen dibuka', 'Wasiat dibuka', 'Akses berakhir'] as $label) {
            $this->login($this->owner)->get('/legacy/trail')->assertOk()->assertSee($label);
            $this->login($this->contactUser)->get('/legacy/trail')->assertOk()->assertSee($label);
        }
        // pihak lain tidak melihat jejak
        $this->login($this->admin)->get('/legacy/trail')->assertOk()->assertDontSee('Permintaan diajukan');

        foreach (['legacy.emergency_requested', 'legacy.emergency_auto_approved', 'legacy.emergency_expired'] as $action) {
            $this->assertSame(1, DB::table('audit_logs')->where('action', $action)->count(), $action);
        }
        $this->assertSame(1, DB::table('file_access_logs')->where('file_id', $this->versionOf($this->shareable)->id)->where('user_id', $this->contactUser->id)->count());
    }

    public function test_jejak_akses_darurat_tidak_dapat_diubah_atau_dihapus(): void
    {
        $request = $this->request($this->designate());

        try {
            DB::table('emergency_access_events')->where('request_id', $request->id)->update(['event' => 'dipalsukan']);
            $this->fail('UPDATE harus ditolak');
        } catch (QueryException $e) {
            $this->assertStringContainsString('append-only', $e->getMessage());
        }
        $this->expectException(QueryException::class);
        DB::table('emergency_access_events')->where('request_id', $request->id)->delete();
    }

    // ---- Skenario E ----

    public function test_skenario_e_warisan_pribadi_lewat_akses_terkendali(): void
    {
        // Pemilik membuat dokumen wasiat privat dan menunjuk kontak.
        $will = $this->shareable;
        $contact = $this->designate(wait: 3);

        // Anggota rumah tangga lain tidak dapat menemukan atau mengunduh dokumen maupun wasiat.
        foreach ([$this->admin, $this->member] as $other) {
            $this->assertFalse($this->canDownload($other, $will));
            $this->login($other)->get('/documents')->assertOk()->assertDontSee('Surat Pesan Keluarga');
            $this->login($other)->get("/will/{$this->will->id}")->assertNotFound();
            $this->login($other)->get('/will')->assertOk()->assertDontSee('Wasiat Aktif');
            $this->assertSame([], app(DocumentSearchProvider::class)->search($other->id, $this->household->id, 'Surat'));
        }

        // Kontak yang ditunjuk belum bisa; setelah alur terkendali (permintaan + masa tunggu) baru bisa.
        $this->assertFalse($this->canDownload($this->contactUser, $will));
        $request = $this->request($contact);
        $this->assertFalse($this->canDownload($this->contactUser, $will));
        $this->travel(4)->days();
        $this->process();
        $this->assertTrue($this->canDownload($this->contactUser, $will));

        // Anggota lain tetap tidak punya akses, termasuk setelah persetujuan.
        $this->assertFalse($this->canDownload($this->admin, $will));
        $this->assertSame('approved', $request->refresh()->status);
    }

    // ---- Penjadwalan, widget, penghapusan akun ----

    public function test_perintah_terjadwal_terdaftar(): void
    {
        $commands = collect(app(Schedule::class)->events())->map(fn ($e) => (string) $e->command)->implode("\n");
        $this->assertStringContainsString('legacy:process-emergency-requests', $commands);
    }

    public function test_widget_dasbor_hanya_untuk_pemilik_dengan_permintaan_menunggu(): void
    {
        $widget = app(PendingEmergencyWidget::class);
        $this->assertNull($widget->render($this->household->id, $this->owner->id));

        $this->request($this->designate());
        $html = (string) $widget->render($this->household->id, $this->owner->id);
        $this->assertStringContainsString('permintaan akses darurat', $html);
        $this->assertStringNotContainsString('Pemilik meninggal', $html);
        $this->assertNull($widget->render($this->household->id, $this->contactUser->id));
        $this->assertNull($widget->render($this->household->id, $this->admin->id));
    }

    public function test_anonimisasi_pemilik_menutup_penunjukan_menghapus_berkas_dan_mencabut_akses(): void
    {
        $request = $this->request($this->designate(wait: 1));
        $this->travel(2)->days();
        $this->process();
        $version = $this->versionOf($this->shareable);

        app(LegacyListeners::class)->onUserAnonymized(new UserAnonymized($this->owner->id));

        $this->assertSame('cancelled', $request->refresh()->status);
        $this->assertFalse(Storage::disk('local')->exists($version->storage_path));
        $this->assertSame(0, LegacyContact::query()->whereNull('revoked_at')->count());
        $this->assertSame(0, DB::table('data_sharing_policies')->whereNull('revoked_at')->count());
        $this->assertSame('revoked', $this->will->refresh()->status);
    }

    public function test_anonimisasi_kontak_menutup_permintaan_terbuka(): void
    {
        $request = $this->request($this->designate());
        app(LegacyListeners::class)->onUserAnonymized(new UserAnonymized($this->contactUser->id));

        $this->assertSame('cancelled', $request->refresh()->status);
        $this->assertSame(0, LegacyContact::query()->whereNull('revoked_at')->count());
    }
}
