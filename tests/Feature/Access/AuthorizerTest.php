<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Application\MemberService;
use App\Shared\Domain\DataClassification;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class AuthorizerTest extends FeatureTestCase
{
    private Authorizer $auth;

    protected function setUp(): void
    {
        parent::setUp();
        $this->auth = app(Authorizer::class);
    }

    public function test_peran_menentukan_izin_dalam_rumah_tangga(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');
        $child = World::member($household, $owner, 'child');
        $ctx = ResourceContext::household($household->id);

        $this->assertTrue($this->auth->allows($owner->id, 'members.manage', $ctx));
        $this->assertTrue($this->auth->allows($member->id, 'family.manage', $ctx));
        $this->assertFalse($this->auth->allows($member->id, 'members.manage', $ctx), 'anggota biasa tidak boleh mengelola anggota');
        $this->assertTrue($this->auth->allows($child->id, 'household.view', $ctx));
        $this->assertFalse($this->auth->allows($child->id, 'family.manage', $ctx));
    }

    public function test_deny_by_default_untuk_izin_yang_tidak_dikenal_dan_non_anggota(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $outsider = World::user('Orang Luar');

        $this->assertFalse($this->auth->allows($owner->id, 'izin.tidak.ada', ResourceContext::household($household->id)));
        $this->assertFalse($this->auth->allows($outsider->id, 'household.view', ResourceContext::household($household->id)));
        $this->assertFalse($this->auth->allows(null, 'household.view', ResourceContext::household($household->id)));
    }

    public function test_peran_berbeda_di_rumah_tangga_berbeda(): void
    {
        $a = World::user('Pemilik A');
        $b = World::user('Pemilik B');
        $hA = World::household($a, ['name' => 'A']);
        $hB = World::household($b, ['name' => 'B']);
        $shared = World::member($hA, $a, 'admin', 'Dua Rumah');
        app(MemberService::class)->add($hB->id, World::personId($shared), 'child', $b->id);

        $this->assertTrue($this->auth->allows($shared->id, 'members.manage', ResourceContext::household($hA->id)));
        $this->assertFalse($this->auth->allows($shared->id, 'members.manage', ResourceContext::household($hB->id)));
    }

    public function test_pencabutan_keanggotaan_langsung_menghapus_akses(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');
        $ctx = ResourceContext::household($household->id);
        $this->assertTrue($this->auth->allows($member->id, 'household.view', $ctx));

        $memberId = \DB::table('household_members')->where('person_id', World::personId($member))->value('id');
        app(MemberService::class)->remove($household->id, $memberId, $owner->id, 'owner');

        $this->assertFalse($this->auth->allows($member->id, 'household.view', $ctx));
        $this->assertDatabaseHas('persons', ['id' => World::personId($member)]);
    }

    public function test_data_privat_hanya_untuk_pemilik_meski_peran_owner(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');
        $noteId = (string) Str::uuid7();
        $ctx = ResourceContext::resource('private_note', $noteId, $household->id, World::personId($member), DataClassification::HighlySensitive);

        $this->assertTrue($this->auth->allows($member->id, 'notes.view', $ctx), 'pemilik boleh');
        $this->assertFalse($this->auth->allows($owner->id, 'notes.view', $ctx), 'pemilik rumah tangga TIDAK otomatis boleh');
    }

    public function test_berbagi_eksplisit_bisa_dicabut_dan_kedaluwarsa_namun_tidak_mewariskan_hak_kelola(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');
        $outsider = World::user('Saudara Jauh');
        $docId = (string) Str::uuid7();
        $ctx = ResourceContext::resource('document', $docId, $household->id, World::personId($member), DataClassification::Private);
        $sharing = app(SharingPolicies::class);

        $this->assertFalse($this->auth->allows($outsider->id, 'documents.view', $ctx));

        $policy = $sharing->share('document', $docId, 'user', $outsider->id, 'view', World::personId($member), $household->id, $member->id);
        $this->assertTrue($this->auth->allows($outsider->id, 'documents.view', $ctx));
        $this->assertFalse($this->auth->allows($outsider->id, 'documents.manage', $ctx), 'berbagi view tidak memberi hak kelola');

        $sharing->revoke($policy, $member->id);
        $this->assertFalse($this->auth->allows($outsider->id, 'documents.view', $ctx));

        $sharing->share('document', $docId, 'user', $outsider->id, 'view', World::personId($member), $household->id, $member->id, now()->addDay());
        $this->assertTrue($this->auth->allows($outsider->id, 'documents.view', $ctx));
        $this->travel(2)->days();
        $this->assertFalse($this->auth->allows($outsider->id, 'documents.view', $ctx), 'kedaluwarsa');
    }

    public function test_akun_tersuspensi_kehilangan_semua_akses(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $this->assertTrue($this->auth->allows($owner->id, 'household.view', ResourceContext::household($household->id)));

        $owner->forceFill(['status' => 'suspended'])->save();
        $this->assertFalse($this->auth->allows($owner->id, 'household.view', ResourceContext::household($household->id)));
    }

    public function test_jejak_audit_tidak_dapat_diubah_atau_dihapus(): void
    {
        World::user('Seseorang');
        $this->expectException(QueryException::class);
        \DB::table('audit_logs')->update(['action' => 'dipalsukan']);
    }
}
