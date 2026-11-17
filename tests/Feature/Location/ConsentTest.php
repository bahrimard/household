<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Application\MemberService;
use App\Modules\Location\Application\ConsentService;
use App\Modules\Location\Application\LocationAccess;
use App\Modules\Location\Domain\ConsentText;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Models\LocationPermission;
use App\Shared\Domain\DataClassification;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

final class ConsentTest extends LocationTestCase
{
    public function test_tanpa_persetujuan_tidak_ada_akses_lokasi(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point()]);

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertOk()->assertJson(['data' => []]);
        $this->web($budi)->get('/location')->assertOk()
            ->assertSee('Belum ada anggota yang membagikan lokasinya kepada Anda.')
            ->assertDontSee('Buka di OpenStreetMap');
    }

    public function test_peran_owner_atau_admin_tidak_otomatis_boleh_melihat_lokasi(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point()]);

        $this->api($owner)->getJson('/api/v1/location/family', $this->h($h->id))->assertOk()->assertJson(['data' => []]);
        $this->web($owner)->get('/location/history?subject='.$ani->id)->assertForbidden();
    }

    public function test_persetujuan_eksplisit_diperlukan_checkbox_tidak_dicentang_ditolak(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();

        $this->web($ani)->post('/location/consents', ['viewer_user_id' => $budi->id, 'scopes' => ['live'], 'duration' => '7'])
            ->assertSessionHasErrors('consent');
        $this->assertSame(0, LocationPermission::query()->count());
    }

    public function test_pemilik_memberi_izin_dan_viewer_melihat_lokasi_terakhir(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();

        $this->web($ani)->post('/location/consents', [
            'viewer_user_id' => $budi->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point(-6.2, 106.8)]);

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertOk()
            ->assertJsonPath('data.0.name', 'Ani Anggota')
            ->assertJsonPath('data.0.sharing', true)
            ->assertJsonPath('data.0.latitude', -6.2)
            ->assertJsonPath('data.0.longitude', 106.8);

        $this->web($budi)->get('/location')->assertOk()->assertSee('Ani Anggota')->assertSee('Buka di OpenStreetMap');
    }

    public function test_pencabutan_langsung_menutup_akses_pada_request_berikutnya(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live', 'history']);
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point()]);

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(1, 'data');
        $this->web($budi)->get('/location/history?subject='.$ani->id)->assertOk();

        foreach (LocationPermission::query()->where('subject_user_id', $ani->id)->get() as $permission) {
            $this->web($ani)->delete('/location/consents/'.$permission->id)->assertRedirect();
        }

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertOk()->assertJsonCount(0, 'data');
        $this->web($budi)->get('/location/history?subject='.$ani->id)->assertForbidden();
    }

    public function test_izin_kedaluwarsa_menutup_akses(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live'], now()->addDays(2));
        $this->share($ani, $h->id, minutes: 1440);
        $this->ingest($ani, $h->id, [$this->point()]);

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(1, 'data');

        $this->travel(3)->days();
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_cakupan_live_dan_history_terpisah(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi, 'owner' => $owner] = $this->family();
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point()]);

        $this->consent($ani, $budi, $h->id, ['live']);
        $this->consent($ani, $owner, $h->id, ['history']);

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(1, 'data');
        $this->web($budi)->get('/location/history?subject='.$ani->id)->assertForbidden();

        $this->api($owner)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(0, 'data');
        $this->web($owner)->get('/location/history?subject='.$ani->id)->assertOk();
    }

    public function test_izin_hanya_berlaku_di_rumah_tangga_tempat_izin_diberikan(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point()]);

        // Budi punya rumah tangga lain; header rumah tangga itu tidak membuka lokasi Ani.
        $other = World::household($budi, ['name' => 'Rumah Lain']);
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($other->id))->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_orang_luar_rumah_tangga_ditolak(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $outsider = World::user('Orang Luar');

        $this->api($outsider)->getJson('/api/v1/location/family', $this->h($h->id))->assertForbidden();
        $this->api($outsider)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertForbidden();
        $this->web($outsider)->get('/location')->assertRedirect(route('households.create'));
    }

    public function test_penerima_harus_anggota_rumah_tangga_yang_sama(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $outsider = World::user('Orang Luar');

        $this->web($ani)->post('/location/consents', ['viewer_user_id' => $outsider->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])
            ->assertSessionHasErrors('viewer_user_id');
        $this->assertSame(0, LocationPermission::query()->count());
    }

    public function test_anggota_yang_dikeluarkan_kehilangan_akses_seketika(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point()]);
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(1, 'data');

        $memberId = DB::table('household_members')->where('person_id', World::personId($budi))->value('id');
        app(MemberService::class)->remove($h->id, $memberId, $owner->id, 'owner');

        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertForbidden();
        $this->assertFalse(app(LocationAccess::class)->canView($budi->id, $ani->id, $h->id, LocationScope::Live));
    }

    public function test_pengguna_lain_tidak_dapat_mencabut_izin_orang_lain_dan_idor_antar_rumah_tangga(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $owner, $h->id);
        $permission = LocationPermission::query()->firstOrFail();

        $this->web($budi)->delete('/location/consents/'.$permission->id)->assertForbidden();
        $this->assertNull($permission->refresh()->revoked_at);

        // Dari rumah tangga lain, id yang sama tidak ditemukan (404), bukan dibocorkan.
        $other = World::household($budi, ['name' => 'Rumah Lain']);
        $this->web($budi, $other->id)->delete('/location/consents/'.$permission->id)->assertNotFound();
    }

    public function test_penerima_dapat_melepas_izin_sendiri(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);
        $permission = LocationPermission::query()->firstOrFail();

        $this->web($budi)->delete('/location/consents/'.$permission->id)->assertRedirect();
        $this->assertNotNull($permission->refresh()->revoked_at);
        $this->assertSame($budi->id, $permission->revoked_by_user_id);
    }

    public function test_memberi_izin_ulang_menggantikan_izin_lama(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live'], now()->addDay());
        $this->consent($ani, $budi, $h->id, ['live']);

        $this->assertSame(2, LocationPermission::query()->count());
        $this->assertSame(1, LocationPermission::query()->active()->count());
        $this->assertNull(LocationPermission::query()->active()->firstOrFail()->expires_at);
    }

    public function test_aturan_input_diri_sendiri_cakupan_dan_batas_waktu(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $svc = app(ConsentService::class);

        $cases = [
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $ani->id, ['live'], null, true),
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $budi->id, ['foo'], null, true),
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $budi->id, [], null, true),
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $budi->id, ['live'], now()->subDay(), true),
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $budi->id, ['live'], now()->addYears(3), true),
            fn () => $svc->grant($ani->id, $h->id, $ani->id, $budi->id, ['live'], null, false),
        ];
        foreach ($cases as $i => $case) {
            try {
                $case();
                $this->fail("Kasus {$i} seharusnya ditolak.");
            } catch (DomainRuleViolation) {
                $this->addToAssertionCount(1);
            }
        }
        $this->assertSame(0, LocationPermission::query()->count());
    }

    public function test_peran_external_tidak_dapat_mengatur_persetujuan(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $external = World::member($h, $owner, 'external', 'Kakek Luar');

        $this->expectException(AuthorizationException::class);
        app(ConsentService::class)->grant($external->id, $h->id, $external->id, $ani->id, ['live'], null, true);
    }

    public function test_izin_dicerminkan_ke_authorizer_dan_dicabut_bersama(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $authorizer = app(Authorizer::class);
        $personId = World::personId($ani);
        $ctx = ResourceContext::resource('location.live', $personId, $h->id, $personId, DataClassification::HighlySensitive);

        $this->assertFalse($authorizer->allows($budi->id, 'location.view', $ctx));
        $this->consent($ani, $budi, $h->id);
        $this->assertTrue($authorizer->allows($budi->id, 'location.view', $ctx));

        $permission = LocationPermission::query()->firstOrFail();
        $this->web($ani)->delete('/location/consents/'.$permission->id);
        $this->assertFalse($authorizer->allows($budi->id, 'location.view', $ctx));
        $this->assertNotNull(DB::table('data_sharing_policies')->where('id', $permission->sharing_policy_id)->value('revoked_at'));
    }

    public function test_versi_teks_persetujuan_dan_audit_tercatat(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);

        $this->assertSame(ConsentText::VERSION, LocationPermission::query()->firstOrFail()->consent_version);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'location.consent_granted')->where('household_id', $h->id)->exists());

        $this->web($ani)->delete('/location/consents/'.LocationPermission::query()->firstOrFail()->id);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'location.consent_revoked')->exists());
    }

    public function test_penerima_diberi_tahu_saat_izin_diberikan(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live', 'emergency']);

        $this->assertSame([$budi->id], $this->notifier->recipientsOf('location.consent_granted'));
        $this->assertStringNotContainsString('-6.', json_encode($this->notifier->sent));
    }

    public function test_lokasi_memang_hanya_dari_izin_aktif_bukan_dari_izin_dicabut_lama(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point()]);

        app(ConsentService::class)->revokeAllFrom($ani->id, $h->id, $ani->id);

        $this->assertSame(0, LocationPermission::query()->active()->count());
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonCount(0, 'data');
    }
}
