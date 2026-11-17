<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use Illuminate\Support\Facades\DB;
use Tests\FeatureTestCase;
use Tests\Support\World;

/** Pergantian peran anggota lewat HTTP, termasuk saat pelaku mengubah perannya sendiri. */
final class MemberRoleChangeTest extends FeatureTestCase
{
    private function roleOf(string $memberId): string
    {
        return (string) DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')->where('hm.id', $memberId)->value('r.key');
    }

    public function test_peran_anggota_bisa_diubah_bolak_balik_oleh_pemilik(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $yuyun = World::member($household, $owner, 'admin', 'Yuyun');
        $memberId = DB::table('household_members')->where('person_id', World::personId($yuyun))->value('id');

        foreach (['member', 'admin', 'owner', 'member', 'owner', 'admin', 'child', 'admin'] as $role) {
            $this->actingAs($owner)->put("/household/members/{$memberId}/role", ['role_key' => $role])
                ->assertSessionHasNoErrors()->assertRedirect(route('household.show'));
            $this->assertSame($role, $this->roleOf($memberId));
            $this->actingAs($owner)->get('/household')->assertOk();
        }
    }

    public function test_peran_yang_sama_tidak_mengubah_apa_apa(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $yuyun = World::member($household, $owner, 'member', 'Yuyun');
        $memberId = DB::table('household_members')->where('person_id', World::personId($yuyun))->value('id');
        $before = DB::table('audit_logs')->count();

        $this->actingAs($owner)->put("/household/members/{$memberId}/role", ['role_key' => 'member'])
            ->assertSessionHas('status');
        $this->assertSame($before, DB::table('audit_logs')->count());
    }

    public function test_admin_tidak_bisa_menunjuk_pemilik_tapi_mendapat_pesan_bukan_error(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin', 'Admin');
        $adminMemberId = DB::table('household_members')->where('person_id', World::personId($admin))->value('id');

        $this->actingAs($admin)->from('/household')->put("/household/members/{$adminMemberId}/role", ['role_key' => 'owner'])
            ->assertRedirect('/household')->assertSessionHasErrors('domain');
        $this->actingAs($admin)->get('/household')->assertOk();
    }

    public function test_anggota_biasa_ditolak_dengan_halaman_ramah_dan_tidak_melihat_kontrol_ubah_peran(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member', 'Yuyun');
        $ownerMemberId = DB::table('household_members')->where('person_id', World::personId($owner))->value('id');

        $this->actingAs($member)->put("/household/members/{$ownerMemberId}/role", ['role_key' => 'member'])
            ->assertForbidden()->assertSee('Anda tidak punya izin');

        $page = $this->actingAs($member)->get('/household')->assertOk();
        $page->assertDontSee('Ubah peran')->assertDontSee('commandfor="dlg-invite"', false);
    }

    public function test_halaman_pemilik_memuat_popup_ubah_peran_dan_konfirmasi_keluarkan(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        World::member($household, $owner, 'member', 'Yuyun');

        $this->actingAs($owner)->get('/household')->assertOk()
            ->assertSee('Ubah peran')
            ->assertSee('Ya, keluarkan')
            ->assertSee('Ubah peran Yuyun');
    }

    public function test_pemilik_menurunkan_diri_lalu_mencoba_naik_lagi_tidak_error_500(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $yuyun = World::member($household, $owner, 'owner', 'Yuyun');
        $yuyunMemberId = DB::table('household_members')->where('person_id', World::personId($yuyun))->value('id');

        // Yuyun (pemilik) menurunkan dirinya sendiri menjadi Administrator: boleh karena masih ada pemilik lain.
        $this->actingAs($yuyun)->put("/household/members/{$yuyunMemberId}/role", ['role_key' => 'admin'])->assertRedirect();
        $this->assertSame('admin', $this->roleOf($yuyunMemberId));

        // Lalu mencoba naik lagi ke pemilik: ditolak dengan pesan, bukan 500.
        $res = $this->actingAs($yuyun)->put("/household/members/{$yuyunMemberId}/role", ['role_key' => 'owner']);
        $this->assertNotSame(500, $res->getStatusCode());
        $res->assertRedirect();
        $this->assertSame('admin', $this->roleOf($yuyunMemberId));

        // Ke Anggota (kehilangan hak kelola), lalu mencoba naik lagi: juga bukan 500.
        $this->actingAs($yuyun)->put("/household/members/{$yuyunMemberId}/role", ['role_key' => 'member'])->assertRedirect();
        foreach (['admin', 'owner'] as $role) {
            $res = $this->actingAs($yuyun)->put("/household/members/{$yuyunMemberId}/role", ['role_key' => $role]);
            $this->assertLessThan(500, $res->getStatusCode(), "naik ke {$role} dari Anggota menghasilkan {$res->getStatusCode()}");
        }
        $this->assertSame('member', $this->roleOf($yuyunMemberId));
        $this->actingAs($yuyun)->get('/household')->assertOk();
    }
}
