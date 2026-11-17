<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use App\Modules\Family\Application\FamilyTreeBuilder;
use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Application\MemberService;
use App\Modules\Family\Application\PersonService;
use App\Modules\Family\Application\RelationshipService;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Family\Mail\HouseholdInvitationMail;
use App\Modules\Family\Models\Relationship;
use App\Modules\Family\Models\RelationshipType;
use App\Modules\Identity\Models\User;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\FeatureTestCase;
use Tests\Support\World;

final class FamilyTest extends FeatureTestCase
{
    private function type(string $key): string
    {
        return (string) RelationshipType::query()->where('key', $key)->whereNull('household_id')->value('id');
    }

    public function test_membuat_rumah_tangga_menjadikan_pembuat_owner_dan_memancarkan_event(): void
    {
        $user = World::user('Budi');
        $events = [];
        \Event::listen(HouseholdCreated::class, function ($e) use (&$events) {
            $events[] = $e;
        });

        $household = World::household($user, ['name' => 'Keluarga Budi', 'base_currency' => 'idr']);

        $this->assertSame('IDR', $household->base_currency);
        $this->assertCount(1, $events);
        $this->assertSame('owner', DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')->where('hm.household_id', $household->id)->value('r.key'));
    }

    public function test_web_buat_rumah_tangga_dan_dashboard(): void
    {
        $user = World::user('Budi');
        $this->actingAs($user)->get('/')->assertOk()->assertSee('Buat rumah tangga');

        $this->actingAs($user)->post('/households', [
            'name' => 'Keluarga Budi', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta',
        ])->assertRedirect(route('dashboard'));

        $this->actingAs($user)->get('/')->assertOk()->assertSee('Keluarga Budi');
        $this->actingAs($user)->get('/household')->assertOk()->assertSee('Anggota');
    }

    public function test_pemilik_terakhir_tidak_bisa_keluar_atau_diturunkan(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $memberId = DB::table('household_members')->where('person_id', World::personId($owner))->value('id');
        $svc = app(MemberService::class);

        $this->expectException(DomainRuleViolation::class);
        $svc->changeRole($household->id, $memberId, 'member', $owner->id, 'owner');
    }

    public function test_banyak_pasangan_dan_anak_dari_orang_tua_berbeda_tanpa_duplikasi_identitas(): void
    {
        $user = World::user('Ayah');
        $actor = $user->id;
        $people = app(PersonService::class);
        $rel = app(RelationshipService::class);
        $ayah = World::personId($user);

        $istri1 = $people->create($actor, ['full_name' => 'Istri Pertama']);
        $istri2 = $people->create($actor, ['full_name' => 'Istri Kedua']);
        $anakA = $people->create($actor, ['full_name' => 'Anak dari Istri Pertama']);
        $anakB = $people->create($actor, ['full_name' => 'Anak dari Istri Kedua']);
        $anakTiri = $people->create($actor, ['full_name' => 'Anak Tiri']);

        $rel->create($actor, $ayah, $istri1->id, $this->type('spouse'), ['start_date' => '2000-01-01', 'end_date' => '2010-05-01']);
        $rel->create($actor, $ayah, $istri2->id, $this->type('spouse'), ['start_date' => '2012-01-01']);
        foreach ([[$ayah, $anakA], [$istri1->id, $anakA->id], [$ayah, $anakB], [$istri2->id, $anakB->id]] as [$parent, $child]) {
            $rel->create($actor, $parent, is_object($child) ? $child->id : $child, $this->type('biological_parent'));
        }
        $rel->create($actor, $ayah, $anakTiri->id, $this->type('step_parent'));

        $tree = app(FamilyTreeBuilder::class)->build($actor, $ayah);
        $this->assertNotNull($tree);
        $this->assertCount(2, $tree['descendants']['spouses'], 'dua pasangan tercatat');
        $this->assertCount(3, $tree['descendants']['children'], 'tiga anak dari orang tua berbeda');

        $statuses = collect($tree['descendants']['spouses'])->pluck('relation.status', 'name')->all();
        $this->assertSame('ended', $statuses['Istri Pertama'], 'riwayat perceraian tetap ada, bukan dihapus');
        $this->assertSame('active', $statuses['Istri Kedua']);

        // Anak punya dua orang tua.
        $anakTree = app(FamilyTreeBuilder::class)->build($actor, $anakA->id);
        $this->assertCount(2, $anakTree['ancestors'][1]);
        $this->assertSame(6, DB::table('persons')->count(), 'satu identitas person per individu (ayah + 5 orang lain)');
    }

    public function test_label_relasi_konsisten_dari_kedua_arah(): void
    {
        $user = World::user('Ayah');
        $anak = app(PersonService::class)->create($user->id, ['full_name' => 'Anak']);
        app(RelationshipService::class)->create($user->id, World::personId($user), $anak->id, $this->type('biological_parent'));

        $dariAyah = app(FamilyTreeBuilder::class)->build($user->id, World::personId($user));
        $dariAnak = app(FamilyTreeBuilder::class)->build($user->id, $anak->id);

        $this->assertSame('Anak kandung', $dariAyah['descendants']['children'][0]['relation']['label']);
        $this->assertSame('Orang tua kandung', $dariAnak['ancestors'][1][0]['relation']['label']);
    }

    public function test_silsilah_melingkar_dan_relasi_ke_diri_sendiri_ditolak(): void
    {
        $user = World::user('Kakek');
        $svc = app(PersonService::class);
        $rel = app(RelationshipService::class);
        $kakek = World::personId($user);
        $ayah = $svc->create($user->id, ['full_name' => 'Ayah']);
        $cucu = $svc->create($user->id, ['full_name' => 'Cucu']);
        $rel->create($user->id, $kakek, $ayah->id, $this->type('biological_parent'));
        $rel->create($user->id, $ayah->id, $cucu->id, $this->type('biological_parent'));

        try {
            $rel->create($user->id, $cucu->id, $kakek, $this->type('biological_parent'));
            $this->fail('seharusnya menolak siklus');
        } catch (DomainRuleViolation $e) {
            $this->assertStringContainsString('melingkar', $e->getMessage());
        }

        $this->expectException(DomainRuleViolation::class);
        $rel->create($user->id, $kakek, $kakek, $this->type('spouse'));
    }

    public function test_relasi_duplikat_aktif_ditolak_termasuk_arah_terbalik_untuk_simetris(): void
    {
        $user = World::user('Suami');
        $istri = app(PersonService::class)->create($user->id, ['full_name' => 'Istri']);
        $rel = app(RelationshipService::class);
        $rel->create($user->id, World::personId($user), $istri->id, $this->type('spouse'));

        $this->expectException(DomainRuleViolation::class);
        $rel->create($user->id, $istri->id, World::personId($user), $this->type('spouse'));
    }

    public function test_constraint_database_menolak_relasi_diri_sendiri(): void
    {
        $user = World::user('X');
        $this->expectException(QueryException::class);
        DB::table('relationships')->insert([
            'id' => (string) Str::uuid7(), 'from_person_id' => World::personId($user), 'to_person_id' => World::personId($user),
            'relationship_type_id' => $this->type('spouse'), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function test_satu_individu_di_dua_rumah_tangga_dengan_identitas_tunggal(): void
    {
        $a = World::user('Pemilik A');
        $b = World::user('Pemilik B');
        $hA = World::household($a, ['name' => 'Rumah A']);
        $hB = World::household($b, ['name' => 'Rumah B']);
        $dua = World::member($hA, $a, 'member', 'Anggota Dua Rumah');
        app(MemberService::class)->add($hB->id, World::personId($dua), 'admin', $b->id);

        $this->assertSame(1, DB::table('persons')->where('full_name', 'Anggota Dua Rumah')->count());
        $this->assertCount(2, app(HouseholdDirectory::class)->forUser($dua->id));
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($dua->id, $hA->id));
        $this->assertSame('admin', app(MembershipLookup::class)->roleKeyFor($dua->id, $hB->id));
    }

    public function test_keluar_dari_rumah_tangga_tidak_menghapus_relasi_atau_person(): void
    {
        $owner = World::user('Owner');
        $household = World::household($owner);
        $anggota = World::member($household, $owner, 'member', 'Menantu');
        app(RelationshipService::class)->create($owner->id, World::personId($owner), World::personId($anggota), $this->type('spouse'));

        $memberId = DB::table('household_members')->where('person_id', World::personId($anggota))->value('id');
        app(MemberService::class)->remove($household->id, $memberId, $owner->id, 'owner');

        $this->assertSame(1, Relationship::query()->count());
        $this->assertDatabaseHas('persons', ['id' => World::personId($anggota)]);
    }

    public function test_undangan_email_diterima_disetujui_dan_relasi_terkonfirmasi(): void
    {
        Mail::fake();
        $owner = World::user('Suami');
        $admin = World::user('Admin Tambahan');
        $household = World::household($owner);
        $svc = app(InvitationService::class);

        [$inv, $token] = $svc->invite($household->id, $owner->id, 'owner', 'Istri@Example.test', 'member', [
            'relationship_type_id' => $this->type('spouse'), 'relationship_person_id' => World::personId($owner), 'relationship_as' => 'from',
        ]);
        Mail::assertSent(HouseholdInvitationMail::class);
        $this->assertNotSame($token, $inv->token_hash, 'token tidak disimpan polos');
        $this->assertSame(hash('sha256', $token), $inv->token_hash);

        $istri = World::user('Istri', 'istri@example.test');

        // Email berbeda ditolak.
        try {
            $svc->accept($token, $admin->id, $admin->email, true);
            $this->fail('email tidak cocok seharusnya ditolak');
        } catch (DomainRuleViolation) {
        }

        $accepted = $svc->accept($token, $istri->id, $istri->email, true);
        $this->assertSame('accepted', $accepted->status, 'diundang pemilik → otomatis disetujui');
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($istri->id, $household->id));
        $this->assertDatabaseHas('relationships', ['verification_status' => 'confirmed', 'status' => 'active']);

        // Undangan tidak bisa dipakai dua kali.
        $this->expectException(DomainRuleViolation::class);
        $svc->accept($token, $istri->id, $istri->email, true);
    }

    public function test_undangan_oleh_admin_menunggu_persetujuan_dan_bisa_ditolak_atau_kedaluwarsa(): void
    {
        Mail::fake();
        $owner = World::user('Owner');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');
        $svc = app(InvitationService::class);

        [$inv, $token] = $svc->invite($household->id, $admin->id, 'admin', 'tamu@example.test', 'member');
        $tamu = World::user('Tamu', 'tamu@example.test');
        $result = $svc->accept($token, $tamu->id, $tamu->email, false);
        $this->assertSame('awaiting_approval', $result->status);
        $this->assertNull(app(MembershipLookup::class)->roleKeyFor($tamu->id, $household->id), 'belum anggota sebelum disetujui');

        $svc->approve($household->id, $inv->id, $owner->id);
        $this->assertSame('member', app(MembershipLookup::class)->roleKeyFor($tamu->id, $household->id));

        // Kedaluwarsa
        [, $token2] = $svc->invite($household->id, $owner->id, 'owner', 'lain@example.test', 'member');
        $this->travel(8)->days();
        $lain = World::user('Lain', 'lain@example.test');
        $this->expectException(DomainRuleViolation::class);
        $svc->accept($token2, $lain->id, $lain->email, false);
    }

    public function test_admin_tidak_boleh_mengundang_pemilik_baru(): void
    {
        Mail::fake();
        $owner = World::user('Owner');
        $household = World::household($owner);
        $admin = World::member($household, $owner, 'admin');

        $this->expectException(DomainRuleViolation::class);
        app(InvitationService::class)->invite($household->id, $admin->id, 'admin', 'x@example.test', 'owner');
    }

    public function test_halaman_pohon_keluarga_dan_akun_anak_dikelola_wali(): void
    {
        $wali = World::user('Ayah Wali');
        $household = World::household($wali);

        $this->actingAs($wali)->post('/household/children', [
            'name' => 'Anak Kecil', 'email' => 'anak@example.test', 'password' => 'KataSandiAnak-1', 'birth_date' => now()->subYears(9)->toDateString(),
        ])->assertSessionHasNoErrors();

        $anakUser = User::query()->where('email', 'anak@example.test')->firstOrFail();
        $this->assertSame($wali->id, $anakUser->managed_by_user_id);
        $this->assertSame('child', app(MembershipLookup::class)->roleKeyFor($anakUser->id, $household->id));
        $this->assertDatabaseHas('relationships', ['from_person_id' => World::personId($wali), 'to_person_id' => World::personId($anakUser)]);

        $this->actingAs($wali)->get('/family/tree')->assertOk()->assertSee('Anak Kecil')->assertSee('Tanggungan');
        $this->actingAs($wali)->get('/family')->assertOk();

        // Anak tidak boleh mengelola keluarga atau mengundang.
        $this->actingAs($anakUser)->post('/household/invitations', ['email' => 'x@example.test', 'role_key' => 'member'])->assertForbidden();
    }

    public function test_akun_anak_dewasa_ditolak(): void
    {
        $wali = World::user('Ayah Wali');
        World::household($wali);

        $this->actingAs($wali)->post('/household/children', [
            'name' => 'Sudah Dewasa', 'email' => 'dewasa@example.test', 'password' => 'KataSandiAnak-1', 'birth_date' => now()->subYears(20)->toDateString(),
        ])->assertSessionHasErrors('birth_date');
    }

    public function test_orang_luar_tidak_dapat_melihat_pohon_atau_halaman_rumah_tangga_lain(): void
    {
        $a = World::user('A');
        $b = World::user('B');
        World::household($a);
        World::household($b);

        $this->actingAs($b)->get('/family/tree/'.World::personId($a))->assertForbidden();
        $this->actingAs($b)->withHeader('X-Household-Id', (string) DB::table('households')->orderBy('created_at')->value('id'))
            ->get('/household')->assertStatus(403);
    }
}
