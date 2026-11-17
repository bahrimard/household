<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Location\Application\ConsentService;
use App\Modules\Location\Application\LocationAccess;
use App\Modules\Location\Application\SettingsService;
use App\Modules\Location\Models\LocationPermission;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

final class HistoryAndGuardianTest extends LocationTestCase
{
    // ---- Riwayat ----

    public function test_pemilik_melihat_riwayat_sendiri_dan_viewer_berizin_history_melihatnya_dengan_audit(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point(-6.2, 106.8, now()->subSeconds(30)), $this->point(-6.3, 106.9, now()->subSeconds(5))]);
        $this->consent($ani, $budi, $h->id, ['history']);

        $this->web($ani)->get('/location/history')->assertOk()->assertSee('Buka di OpenStreetMap');
        $response = $this->web($budi)->get('/location/history?subject='.$ani->id)->assertOk();
        $this->assertSame(2, substr_count($response->getContent(), 'mlat='));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'location.history_viewed')->where('user_id', $budi->id)->exists());
        $this->assertFalse(DB::table('audit_logs')->where('action', 'location.history_viewed')->where('user_id', $ani->id)->exists());
    }

    public function test_riwayat_difilter_rentang_tanggal(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point()]);

        $future = now()->addDays(3)->toDateString();
        $this->web($ani)->get('/location/history?from='.$future)->assertOk()->assertSee('Belum ada riwayat pada rentang ini.');
        $this->web($ani)->get('/location/history?from='.now()->subDay()->toDateString().'&to='.now()->toDateString())->assertOk()->assertSee('mlat=', false);
    }

    public function test_riwayat_rumah_tangga_lain_tidak_bocor(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point()]);
        $this->consent($ani, $budi, $h->id, ['history']);

        $other = World::household($budi, ['name' => 'Rumah Lain']);
        $this->web($budi, $other->id)->get('/location/history?subject='.$ani->id)->assertForbidden();
    }

    // ---- Wali dan anak ----

    public function test_wali_memberi_persetujuan_atas_nama_anak_dan_anak_tidak_dapat_mencabutnya(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $child = $this->child($h, $owner);

        $this->web($owner)->post('/location/consents', [
            'subject_user_id' => $child->id, 'viewer_user_id' => $ani->id,
            'scopes' => ['live', 'emergency'], 'duration' => 'continuous', 'consent' => '1',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $permissions = LocationPermission::query()->where('subject_user_id', $child->id)->get();
        $this->assertCount(2, $permissions);
        $this->assertTrue($permissions->every(fn ($p) => $p->guardian_managed && $p->granted_by_user_id === $owner->id));

        $this->web($child)->get('/location')->assertOk()->assertSee('diatur wali')->assertSee('Dicabut oleh wali');
        $this->web($child)->delete('/location/consents/'.$permissions[0]->id)->assertForbidden();
        $this->assertNull($permissions[0]->refresh()->revoked_at);

        $this->web($owner)->delete('/location/consents/'.$permissions[0]->id)->assertRedirect();
        $this->assertNotNull($permissions[0]->refresh()->revoked_at);
    }

    public function test_halaman_wali_menampilkan_anak_yang_dikelola(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->child($h, $owner, 'Si Bungsu');

        $this->web($owner)->get('/location')->assertOk()->assertSee('Anak yang Anda kelola: Si Bungsu');
        $this->web($ani)->get('/location')->assertOk()->assertDontSee('Anak yang Anda kelola');
    }

    public function test_anak_dapat_mengatur_persetujuannya_sendiri_dan_mencabutnya(): void
    {
        ['household' => $h, 'owner' => $owner] = $this->family();
        $child = $this->child($h, $owner);

        $this->web($child)->post('/location/consents', ['viewer_user_id' => $owner->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])->assertRedirect();
        $permission = LocationPermission::query()->where('subject_user_id', $child->id)->firstOrFail();
        $this->assertFalse($permission->guardian_managed);

        $this->web($child)->delete('/location/consents/'.$permission->id)->assertRedirect();
        $this->assertNotNull($permission->refresh()->revoked_at);
    }

    public function test_orang_dewasa_tidak_dapat_dipaksa_wali_ditolak(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();

        $this->web($owner)->post('/location/consents', ['subject_user_id' => $ani->id, 'viewer_user_id' => $owner->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])
            ->assertForbidden();
        $this->assertSame(0, LocationPermission::query()->count());

        // Mencabut izin orang dewasa atas nama dirinya juga ditolak.
        $this->consent($ani, $budi, $h->id);
        $this->web($owner)->delete('/location/consents/'.LocationPermission::query()->firstOrFail()->id)->assertForbidden();
    }

    public function test_admin_tanpa_hubungan_perwalian_bukan_wali(): void
    {
        ['household' => $h, 'owner' => $owner] = $this->family();
        $child = $this->child($h, $owner);
        $admin = World::member($h, $owner, 'admin', 'Admin Biasa');

        $this->expectException(AuthorizationException::class);
        app(ConsentService::class)->grant($admin->id, $h->id, $child->id, $owner->id, ['live'], null, true);
    }

    public function test_wali_anak_lain_tidak_berwenang_atas_anak_ini(): void
    {
        ['household' => $h, 'owner' => $owner] = $this->family();
        $childA = $this->child($h, $owner, 'Anak A');
        $otherGuardian = World::member($h, $owner, 'admin', 'Wali Lain');
        $childB = $this->child($h, $otherGuardian, 'Anak B');

        $this->assertSame(1, count(app(LocationAccess::class)->managedChildren($otherGuardian->id, $h->id)));
        $this->web($otherGuardian)->post('/location/consents', ['subject_user_id' => $childA->id, 'viewer_user_id' => $owner->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])
            ->assertForbidden();
        $this->web($otherGuardian)->post('/location/consents', ['subject_user_id' => $childB->id, 'viewer_user_id' => $owner->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
    }

    public function test_masa_simpan_diatur_pemilik_atau_wali_dan_divalidasi(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $child = $this->child($h, $owner);
        $settings = app(SettingsService::class);

        $this->assertSame(30, $settings->retentionDays($ani->id));
        $this->web($ani)->put('/location/settings', ['retention_days' => 7])->assertRedirect();
        $this->assertSame(7, $settings->retentionDays($ani->id));

        $this->web($owner)->put('/location/settings', ['retention_days' => 14, 'subject_user_id' => $child->id])->assertRedirect();
        $this->assertSame(14, $settings->retentionDays($child->id));

        $this->web($owner)->put('/location/settings', ['retention_days' => 14, 'subject_user_id' => $ani->id])->assertForbidden();
        $this->web($ani)->put('/location/settings', ['retention_days' => 0])->assertSessionHasErrors('retention_days');
        $this->web($ani)->put('/location/settings', ['retention_days' => 400])->assertSessionHasErrors('retention_days');
    }

    public function test_domain_menolak_masa_simpan_tidak_valid(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->expectException(DomainRuleViolation::class);
        app(SettingsService::class)->setRetention($ani->id, $h->id, $ani->id, 1000);
    }
}
