<?php

declare(strict_types=1);

namespace Tests\Feature\Legacy;

use App\Modules\Legacy\Application\WillService;
use App\Modules\Legacy\Infrastructure\DocumentSearchProvider;
use App\Modules\Legacy\Models\Will;
use App\Modules\Legacy\Models\WillBeneficiary;
use App\Modules\Legacy\Models\WillVersion;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

final class WillTest extends LegacyTestCase
{
    private function wills(): WillService
    {
        return app(WillService::class);
    }

    private function makeWill(string $content = 'Warisan rumah untuk anak-anak.', array $beneficiaries = []): Will
    {
        return $this->wills()->create($this->owner->id, $this->household->id, 'Wasiat Utama', [
            'content' => $content,
            'beneficiaries' => $beneficiaries ?: [
                ['name' => 'Siti Aminah', 'share_percent' => '60'],
                ['name' => 'Budi Kecil', 'share_percent' => '40', 'notes' => 'wali: paman'],
            ],
        ]);
    }

    public function test_membuat_wasiat_sebagai_draf_dengan_versi_pertama_tersegel(): void
    {
        $this->login($this->owner)->post('/will', [
            'title' => 'Wasiat Saya', 'content' => 'Isi wasiat pertama',
            'beneficiaries' => [['name' => 'Anak Pertama', 'share_percent' => '50'], ['name' => '', 'share_percent' => '']],
        ])->assertRedirect();

        $will = Will::query()->firstOrFail();
        $this->assertSame('draft', $will->status);
        $version = WillVersion::query()->where('will_id', $will->id)->firstOrFail();
        $this->assertSame(1, $version->version_number);
        $this->assertNotNull($version->sealed_at);
        $this->assertSame($version->id, $will->current_version_id);
        $this->assertSame(1, WillBeneficiary::query()->where('will_version_id', $version->id)->count());
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'will.created')->count());
    }

    public function test_isi_wasiat_dan_penerima_terenkripsi_di_database(): void
    {
        $will = $this->makeWill('RAHASIA-ISI-WASIAT');
        $version = WillVersion::query()->findOrFail($will->current_version_id);

        $this->assertStringNotContainsString('RAHASIA-ISI-WASIAT', (string) DB::table('will_versions')->where('id', $version->id)->value('content'));
        $names = DB::table('will_beneficiaries')->where('will_version_id', $version->id)->pluck('name')->implode('|');
        $this->assertStringNotContainsString('Siti Aminah', $names);
        $this->assertSame('RAHASIA-ISI-WASIAT', $version->content);
    }

    public function test_versi_wasiat_dan_penerima_imutable_di_database(): void
    {
        $will = $this->makeWill();
        $version = WillVersion::query()->findOrFail($will->current_version_id);

        foreach ([
            fn () => DB::table('will_versions')->where('id', $version->id)->update(['change_note' => 'diubah']),
            fn () => DB::table('will_versions')->where('id', $version->id)->delete(),
            fn () => DB::table('will_beneficiaries')->where('will_version_id', $version->id)->update(['share_percent' => '99']),
            fn () => DB::table('will_beneficiaries')->where('will_version_id', $version->id)->delete(),
        ] as $mutation) {
            try {
                DB::transaction($mutation);
                $this->fail('mutasi harus ditolak database');
            } catch (QueryException $e) {
                $this->assertStringContainsString('append-only', $e->getMessage());
            }
        }
        $this->assertSame(2, WillBeneficiary::query()->where('will_version_id', $version->id)->count());
    }

    public function test_versi_baru_tidak_mengubah_versi_lama(): void
    {
        $will = $this->makeWill('versi satu');
        $v1 = WillVersion::query()->findOrFail($will->current_version_id);

        $this->login($this->owner)->post("/will/{$will->id}/versions", [
            'content' => 'versi dua', 'change_note' => 'ubah pembagian',
            'beneficiaries' => [['name' => 'Siti Aminah', 'share_percent' => '100']],
        ])->assertRedirect();

        $will->refresh();
        $v2 = WillVersion::query()->findOrFail($will->current_version_id);
        $this->assertSame(2, $v2->version_number);
        $this->assertSame('versi dua', $v2->content);
        $this->assertSame('versi satu', WillVersion::query()->findOrFail($v1->id)->content);
        $this->assertSame(2, WillBeneficiary::query()->where('will_version_id', $v1->id)->count());
        $this->assertSame(1, WillBeneficiary::query()->where('will_version_id', $v2->id)->count());
        $this->login($this->owner)->get("/will/{$will->id}")->assertOk()->assertSee('versi dua')->assertSee('ubah pembagian');
    }

    public function test_hanya_pemilik_rumah_tangga_yang_dapat_membuat_wasiat(): void
    {
        foreach ([$this->admin, $this->member] as $user) {
            $this->login($user)->get('/will/create')->assertForbidden();
            $this->login($user)->post('/will', ['title' => 'x', 'content' => 'y'])->assertForbidden();
        }
        $this->assertSame(0, Will::query()->count());
        $this->login($this->member)->get('/will')->assertOk()->assertDontSee('Buat catatan wasiat');
    }

    public function test_orang_lain_termasuk_owner_dan_admin_rumah_tangga_tidak_bisa_melihat_wasiat(): void
    {
        $other = World::user('Pemilik Lain');
        $h2 = World::household($other, ['name' => 'Rumah Lain']);
        $will = $this->wills()->create($other->id, $h2->id, 'Wasiat Orang Lain', ['content' => 'sangat rahasia']);
        $mine = $this->makeWill();

        $this->login($this->owner)->get("/will/{$will->id}")->assertNotFound();
        $this->login($this->owner)->post("/will/{$will->id}/versions", ['content' => 'dirusak'])->assertNotFound();
        $this->login($this->owner)->post("/will/{$will->id}/revoke")->assertNotFound();
        $this->login($this->owner)->get('/will')->assertOk()->assertDontSee('Wasiat Orang Lain');

        foreach ([$this->admin, $this->member, $other] as $intruder) {
            $this->login($intruder)->get("/will/{$mine->id}")->assertNotFound();
            $this->login($intruder)->post("/will/{$mine->id}/versions", ['content' => 'dirusak'])->assertNotFound();
        }
        $this->assertSame(1, WillVersion::query()->where('will_id', $will->id)->count());
        $this->assertGreaterThanOrEqual(5, DB::table('audit_logs')->where('action', 'will.access_denied')->count());
    }

    public function test_layanan_menolak_non_pemilik_walau_dipanggil_langsung(): void
    {
        $will = $this->makeWill();
        $this->expectException(AuthorizationException::class);
        $this->wills()->addVersion($will, $this->admin->id, ['content' => 'x']);
    }

    public function test_aktifkan_dan_cabut_wasiat_bersifat_final(): void
    {
        $will = $this->makeWill();
        $this->login($this->owner)->post("/will/{$will->id}/activate")->assertRedirect();
        $this->assertSame('active', $will->refresh()->status);

        $this->login($this->owner)->post("/will/{$will->id}/revoke")->assertRedirect();
        $this->assertSame('revoked', $will->refresh()->status);

        $this->login($this->owner)->post("/will/{$will->id}/versions", ['content' => 'terlambat'])->assertStatus(302)->assertSessionHasErrors();
        $this->assertSame(1, WillVersion::query()->where('will_id', $will->id)->count());

        $this->expectException(DomainRuleViolation::class);
        $this->wills()->activate($will->refresh(), $this->owner->id);
    }

    public function test_total_persentase_melebihi_seratus_ditolak_tanpa_menyimpan_apa_pun(): void
    {
        try {
            $this->makeWill(beneficiaries: [['name' => 'A', 'share_percent' => '70'], ['name' => 'B', 'share_percent' => '40']]);
            $this->fail('seharusnya ditolak');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('100', $e->getMessage());
        }
        $this->assertSame(0, Will::query()->count());
        $this->assertSame(0, WillVersion::query()->count());
    }

    public function test_aktivasi_membutuhkan_versi_dan_tautan_dokumen_milik_sendiri(): void
    {
        $own = $this->makeDocument();
        $theirs = $this->makeDocument($this->member, ['title' => 'Dokumen Anggota']);

        $will = $this->wills()->create($this->owner->id, $this->household->id, 'Wasiat Berlampiran', [
            'content' => 'lihat lampiran', 'document_version_id' => $own->current_version_id,
        ]);
        $this->assertSame($own->current_version_id, WillVersion::query()->findOrFail($will->current_version_id)->document_version_id);
        $this->login($this->owner)->get("/will/{$will->id}")->assertOk()->assertSee('Unduh berkas pendukung');

        $this->expectException(DomainRuleViolation::class);
        $this->wills()->addVersion($will, $this->owner->id, ['content' => 'curang', 'document_version_id' => $theirs->current_version_id]);
    }

    public function test_pembukaan_wasiat_dicatat_di_audit_tanpa_isi(): void
    {
        $will = $this->makeWill('ISI-SANGAT-RAHASIA');
        $this->login($this->owner)->get("/will/{$will->id}")->assertOk()->assertSee('ISI-SANGAT-RAHASIA')->assertSee('bukan wasiat yang sah');

        $log = DB::table('audit_logs')->where('action', 'will.viewed')->first();
        $this->assertNotNull($log);
        $this->assertStringNotContainsString('RAHASIA', (string) $log->metadata);
    }

    public function test_wasiat_tidak_diindeks_pencarian_dokumen(): void
    {
        $this->makeWill('kata-kunci-wasiat-unik');
        $results = app(DocumentSearchProvider::class)->search($this->owner->id, $this->household->id, 'kata-kunci-wasiat-unik');
        $this->assertSame([], $results);
    }

    public function test_tanggal_dokumen_tidak_valid_dan_isi_kosong_ditolak(): void
    {
        $this->login($this->owner)->post('/will', ['title' => 'x', 'content' => ''])->assertSessionHasErrors('content');
        $this->login($this->owner)->post('/will', ['title' => 'x', 'content' => 'isi', 'document_date' => 'bukan-tanggal'])->assertSessionHasErrors('document_date');
        $this->assertSame(0, Will::query()->count());
    }
}
