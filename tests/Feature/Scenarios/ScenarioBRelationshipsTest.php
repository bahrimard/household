<?php

declare(strict_types=1);

namespace Tests\Feature\Scenarios;

use App\Modules\Family\Models\Person;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Feature\Scenarios\Concerns\ScenarioHelpers;
use Tests\FeatureTestCase;
use Tests\Support\World;

/**
 * PRD §19.4 Skenario B lewat HTTP: banyak pasangan (satu sudah berakhir), anak dari orang tua berbeda, keanggotaan di dua
 * rumah tangga dengan SATU identitas person; pohon keluarga dan dasbor tidak error; keluar dari rumah tangga tidak menghapus relasi.
 */
final class ScenarioBRelationshipsTest extends FeatureTestCase
{
    use ScenarioHelpers;

    private function type(string $key): string
    {
        return (string) DB::table('relationship_types')->whereNull('household_id')->where('key', $key)->value('id');
    }

    private function person(string $name, string $role = 'member', ?string $birth = null): string
    {
        $this->post('/family/persons', ['full_name' => $name, 'add_to_household' => '1', 'role_key' => $role, 'birth_date' => $birth, 'gender' => 'female'])->assertRedirect()->assertSessionHasNoErrors();

        return (string) Person::query()->where('full_name', $name)->value('id');
    }

    public function test_skenario_b_relasi_kompleks_satu_identitas_dua_rumah_tangga(): void
    {
        $budi = World::user('Budi Banyak Relasi');
        $budiPerson = World::personId($budi);
        $this->actingAs($budi)->post('/households', ['name' => 'Rumah Utama', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $h1 = (string) DB::table('households')->where('name', 'Rumah Utama')->value('id');

        // Pasangan pertama (sudah berakhir), pasangan kedua (aktif), dan seorang anak dari tiap pasangan.
        $ani = $this->person('Ani Mantan Istri');
        $citra = $this->person('Citra Istri Kedua');
        $dodi = $this->person('Dodi Anak Pertama', 'child', '2012-05-01');
        $eka = $this->person('Eka Anak Kedua', 'child', '2020-08-17');
        $fajar = $this->person('Fajar Anak Tiri', 'child', '2015-01-01');   // anak Citra dari pernikahan sebelumnya

        $rel = fn (string $from, string $to, string $type, array $extra = []) => $this->post('/family/relationships', ['from_person_id' => $from, 'to_person_id' => $to, 'relationship_type_id' => $this->type($type)] + $extra)->assertSessionHasNoErrors();
        $rel($budiPerson, $ani, 'spouse', ['start_date' => '2008-01-01']);
        $rel($budiPerson, $citra, 'spouse', ['start_date' => '2018-01-01']);
        $rel($budiPerson, $dodi, 'biological_parent');
        $rel($ani, $dodi, 'biological_parent');
        $rel($budiPerson, $eka, 'biological_parent');
        $rel($citra, $eka, 'biological_parent');
        $rel($citra, $fajar, 'biological_parent');
        $rel($budiPerson, $fajar, 'step_parent');

        // Perceraian: relasi pasangan pertama diakhiri (riwayat tetap).
        $first = (string) DB::table('relationships')->where('relationship_type_id', $this->type('spouse'))->where('to_person_id', $ani)->value('id');
        $this->post('/family/relationships/'.$first.'/end', ['end_date' => '2016-06-30'])->assertSessionHasNoErrors();
        $this->assertSame('ended', DB::table('relationships')->where('id', $first)->value('status'));

        // Siklus silsilah ditolak: Dodi menjadi orang tua Budi.
        $this->post('/family/relationships', ['from_person_id' => $dodi, 'to_person_id' => $budiPerson, 'relationship_type_id' => $this->type('biological_parent')])->assertSessionHasErrors();
        // Duplikat aktif ditolak.
        $this->post('/family/relationships', ['from_person_id' => $citra, 'to_person_id' => $budiPerson, 'relationship_type_id' => $this->type('spouse')])->assertSessionHasErrors();

        // Rumah tangga kedua milik Budi: satu orang (Citra) juga anggota di sana, tanpa duplikasi identitas.
        $this->post('/households', ['name' => 'Rumah Kedua', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'])->assertRedirect();
        $h2 = (string) DB::table('households')->where('name', 'Rumah Kedua')->value('id');
        $this->assertNotSame($h1, $h2);
        $this->post('/family/persons', ['full_name' => 'Gita Pengasuh', 'add_to_household' => '1', 'role_key' => 'external'])->assertRedirect();

        // Budi (user yang sama) diundang ke rumah ketiga oleh pemilik lain; person-nya TIDAK digandakan.
        $lain = World::user('Pemilik Lain');
        $h3 = World::household($lain, ['name' => 'Rumah Ketiga'])->id;
        Mail::fake();
        $this->forgetAuth();
        $this->actingAs($lain)->withSession(['household_id' => $h3])->post('/household/invitations', ['email' => $budi->email, 'role_key' => 'member'])->assertSessionHasNoErrors();
        $token = $this->invitationTokenSentTo($budi->email);
        $this->forgetAuth();
        $personCountBefore = DB::table('persons')->count();
        $this->actingAs($budi)->post('/invitations/'.$token.'/accept')->assertRedirect();
        $this->assertSame($personCountBefore, DB::table('persons')->count());
        $this->assertSame(3, DB::table('household_members')->where('person_id', $budiPerson)->where('status', 'active')->count());
        $this->assertSame(1, DB::table('person_user_links')->where('user_id', $budi->id)->count());

        // Pohon keluarga dan semua halaman keluarga dapat dibuka dari setiap rumah tangga, tanpa error.
        foreach ([$h1, $h2, $h3] as $hid) {
            $this->withSession(['household_id' => $hid]);
            $this->get('/')->assertOk();
            $this->get('/family')->assertOk();
            $this->get('/family/tree')->assertOk();
            $this->get('/household')->assertOk();
        }
        $this->withSession(['household_id' => $h1]);
        $tree = $this->get('/family/tree/'.$budiPerson);
        $tree->assertOk()->assertSee('Citra Istri Kedua')->assertSee('Ani Mantan Istri')->assertSee('Dodi Anak Pertama')->assertSee('Eka Anak Kedua')->assertSee('Fajar Anak Tiri');
        $this->get('/family/tree/'.$dodi)->assertOk()->assertSee('Ani Mantan Istri')->assertSee('Budi Banyak Relasi');
        $this->get('/family/tree/'.$eka)->assertOk()->assertSee('Citra Istri Kedua');
        $this->get('/family/tree/'.$budiPerson.'?type=spouse')->assertOk();
        // Orang tua berbeda: Dodi dan Eka berbagi Budi tetapi punya ibu berbeda.
        $parentsOfDodi = DB::table('relationships')->where('to_person_id', $dodi)->where('relationship_type_id', $this->type('biological_parent'))->pluck('from_person_id')->all();
        $parentsOfEka = DB::table('relationships')->where('to_person_id', $eka)->where('relationship_type_id', $this->type('biological_parent'))->pluck('from_person_id')->all();
        $this->assertEqualsCanonicalizing([$budiPerson, $ani], $parentsOfDodi);
        $this->assertEqualsCanonicalizing([$budiPerson, $citra], $parentsOfEka);

        // Rumah tangga ketiga: Budi tidak melihat anggota rumah tangga lain di pohon dari sudut pandang pemilik lain,
        // dan pemilik lain TIDAK dapat membuka detail person Budi di rumah tangga yang tidak dibagi (hanya relasi lewat rumah ketiga).
        $this->forgetAuth();
        $this->actingAs($lain)->withSession(['household_id' => $h3]);
        $this->get('/family/persons/'.$dodi.'/edit')->assertForbidden();
        // Kerabat jauh hanya tampil sebagai nama (tanpa tanggal lahir/jenis kelamin).
        $remote = $this->get('/family/tree/'.$dodi)->assertOk()->viewData('tree');
        $this->assertFalse($remote['root']['detail']);
        $this->assertNull($remote['root']['birth_date']);

        // Budi keluar dari Rumah Ketiga: identitas dan semua relasi tetap ada.
        $relCount = DB::table('relationships')->count();
        $memberRow = (string) DB::table('household_members')->where('household_id', $h3)->where('person_id', $budiPerson)->value('id');
        $this->forgetAuth();
        $this->actingAs($budi)->withSession(['household_id' => $h3])->delete('/household/members/'.$memberRow)->assertRedirect(route('dashboard'));
        $this->assertSame('left', DB::table('household_members')->where('id', $memberRow)->value('status'));
        $this->assertSame($relCount, DB::table('relationships')->count());
        $this->assertSame(1, DB::table('persons')->where('id', $budiPerson)->count());
        $this->assertSame(2, DB::table('household_members')->where('person_id', $budiPerson)->where('status', 'active')->count());
        // Rumah ketiga tidak lagi dapat diakses; rumah utama tetap.
        $this->withSession(['household_id' => $h3]);
        $this->get('/household')->assertDontSee('Rumah Ketiga');
        $this->withSession(['household_id' => $h1])->get('/family/tree')->assertOk()->assertSee('Citra Istri Kedua');
    }
}
