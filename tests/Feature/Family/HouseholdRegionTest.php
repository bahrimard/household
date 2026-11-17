<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use App\Modules\Family\Application\HouseholdService;
use App\Modules\Family\Models\Household;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\FeatureTestCase;
use Tests\Support\RegionFixture;
use Tests\Support\World;

/** Alamat terstruktur rumah tangga: wilayah Kemendagri, negara, mata uang, zona waktu dari data acuan. */
final class HouseholdRegionTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
    }

    /** @return array<string, string> */
    private function base(array $extra = []): array
    {
        return $extra + ['name' => 'Keluarga Alamat', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta'];
    }

    /** @return array<string, string> */
    private function chain(): array
    {
        return ['province_code' => '32', 'regency_code' => '32.73', 'district_code' => '32.73.01', 'village_code' => '32.73.01.1002'];
    }

    public function test_web_membuat_rumah_tangga_dengan_wilayah_lengkap_dan_teks_lama_ikut_terisi(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->post('/households', $this->base($this->chain() + ['address' => 'Jl. Contoh 1', 'postal_code' => '40152']))
            ->assertSessionHasNoErrors()->assertRedirect(route('dashboard'));

        $h = Household::query()->where('name', 'Keluarga Alamat')->firstOrFail();
        $this->assertSame('32.73.01.1002', $h->village_code);
        $this->assertSame('32.73', $h->regency_code);
        $this->assertSame('Jawa Barat', $h->state, 'teks lama diisi dari nama resmi');
        $this->assertSame('Kota Bandung', $h->regional);

        $this->actingAs($user)->get('/household')->assertOk()->assertSee('Isola, Sukasari, Kota Bandung, Jawa Barat');
    }

    public function test_wilayah_sebagian_diterima_dan_tanpa_wilayah_tetap_sah(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->post('/households', $this->base(['name' => 'Hanya Provinsi', 'province_code' => '31']))->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/households', $this->base(['name' => 'Tanpa Wilayah']))->assertSessionHasNoErrors();

        $p = Household::query()->where('name', 'Hanya Provinsi')->firstOrFail();
        $this->assertSame('31', $p->province_code);
        $this->assertNull($p->regency_code);
        $this->assertSame('Daerah Khusus Ibukota Jakarta', $p->state);
        $this->assertNull(Household::query()->where('name', 'Tanpa Wilayah')->value('province_code'));
    }

    /** @return array<string, array{array<string, string>}> */
    public static function invalidChains(): array
    {
        return [
            'kabupaten bukan anak provinsi' => [['province_code' => '31', 'regency_code' => '32.73']],
            'celah tingkat' => [['province_code' => '32', 'district_code' => '32.73.01']],
            'kode tidak ada' => [['province_code' => '32', 'regency_code' => '32.99']],
            'kelurahan dari kecamatan lain' => [['province_code' => '32', 'regency_code' => '32.73', 'district_code' => '32.73.01', 'village_code' => '32.04.01.2001']],
            'kabupaten tanpa provinsi' => [['regency_code' => '32.73']],
        ];
    }

    #[DataProvider('invalidChains')]
    public function test_rantai_wilayah_tidak_sah_ditolak_dan_tidak_membuat_rumah_tangga(array $codes): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->post('/households', $this->base($codes))->assertSessionHasErrors('province_code');

        $this->assertSame(0, Household::query()->where('name', 'Keluarga Alamat')->count());
    }

    public function test_format_kode_wilayah_tak_sah_ditolak_validasi(): void
    {
        $user = World::user('Budi');

        foreach (["32' OR 1=1", '3', '32.7', ['32']] as $bad) {
            $this->actingAs($user)->post('/households', $this->base(['province_code' => $bad]))->assertSessionHasErrors('province_code');
        }
    }

    public function test_alamat_luar_negeri_membuang_kode_wilayah_dan_memakai_teks_bebas(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->post('/households', $this->base(['country_code' => 'SG', 'timezone' => 'Asia/Singapore', 'state' => 'Central', 'regional' => 'Singapore'] + $this->chain()))
            ->assertSessionHasNoErrors();

        $h = Household::query()->where('name', 'Keluarga Alamat')->firstOrFail();
        $this->assertNull($h->province_code);
        $this->assertNull($h->village_code);
        $this->assertSame('Central', $h->state);
        $this->assertSame('Singapore', $h->regional);
    }

    public function test_negara_mata_uang_dan_zona_waktu_divalidasi_terhadap_data_acuan(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->post('/households', $this->base(['country_code' => 'ZZ']))->assertSessionHasErrors('country_code');
        $this->actingAs($user)->post('/households', $this->base(['base_currency' => 'XAU']))->assertSessionHasErrors('base_currency');
        $this->actingAs($user)->post('/households', $this->base(['base_currency' => 'ABC']))->assertSessionHasErrors('base_currency');
        $this->actingAs($user)->post('/households', $this->base(['timezone' => 'Mars/Olympus']))->assertSessionHasErrors('timezone');
        $this->actingAs($user)->post('/households', $this->base(['country_code' => 'id', 'base_currency' => 'USD']))->assertSessionHasNoErrors();
        $this->assertSame('USD', Household::query()->where('name', 'Keluarga Alamat')->value('base_currency'));
        $this->assertSame('ID', Household::query()->where('name', 'Keluarga Alamat')->value('country_code'));
    }

    public function test_layanan_menolak_wilayah_tak_sah_walau_dipanggil_tanpa_web(): void
    {
        $user = World::user('Budi');

        $this->expectException(DomainRuleViolation::class);
        app(HouseholdService::class)->create($user->id, $this->base(['province_code' => '31', 'regency_code' => '32.73']));
    }

    public function test_ubah_pengaturan_mengisi_mengganti_dan_mengosongkan_wilayah(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);

        $this->actingAs($owner)->put('/household', $this->base($this->chain()))->assertSessionHasNoErrors();
        $this->assertSame('32.73.01', $household->fresh()->district_code);

        // Ganti ke provinsi lain: kolom bawahnya otomatis kosong (form mengirim kosong untuk tingkat bawah).
        $this->actingAs($owner)->put('/household', $this->base(['province_code' => '31', 'regency_code' => '', 'district_code' => '', 'village_code' => '']))->assertSessionHasNoErrors();
        $fresh = $household->fresh();
        $this->assertSame('31', $fresh->province_code);
        $this->assertNull($fresh->regency_code);
        $this->assertNull($fresh->village_code);
        $this->assertSame('Daerah Khusus Ibukota Jakarta', $fresh->state);
        $this->assertNull($fresh->regional);

        // Rantai salah tidak mengubah apa pun.
        $this->actingAs($owner)->put('/household', $this->base(['province_code' => '32', 'regency_code' => '31.71']))->assertSessionHasErrors('province_code');
        $this->assertSame('31', $household->fresh()->province_code);
    }

    public function test_ubah_pengaturan_tanpa_kunci_wilayah_tidak_menyentuh_wilayah_tersimpan(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner, $this->chain());

        $this->actingAs($owner)->put('/household', $this->base(['name' => 'Nama Baru']))->assertSessionHasNoErrors();

        $fresh = $household->fresh();
        $this->assertSame('Nama Baru', $fresh->name);
        $this->assertSame('32.73.01.1002', $fresh->village_code);
        $this->assertSame('Kota Bandung', $fresh->regional);
    }

    public function test_pindah_ke_negara_lain_mengosongkan_kode_wilayah_lama(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner, $this->chain());

        $this->actingAs($owner)->put('/household', $this->base(['country_code' => 'MY', 'timezone' => 'Asia/Kuala_Lumpur']))->assertSessionHasNoErrors();

        $this->assertNull($household->fresh()->province_code);
        $this->assertNull($household->fresh()->village_code);
    }

    public function test_hanya_pengelola_yang_boleh_mengubah_alamat_idor(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member');
        $stranger = World::user('Orang Asing');
        World::household($stranger, ['name' => 'Rumah Lain']);

        $this->actingAs($member)->put('/household', $this->base($this->chain()))->assertForbidden();
        $this->assertNull($household->fresh()->province_code);

        // Orang asing mengubah rumah tangganya sendiri; rumah tangga lain tidak tersentuh.
        $this->actingAs($stranger)->put('/household', $this->base(['name' => 'Rumah Lain'] + $this->chain()))->assertSessionHasNoErrors();
        $this->assertNull($household->fresh()->province_code);
    }

    public function test_database_menolak_rantai_rusak_dan_menjaga_fk(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);

        foreach ([
            ['regency_code' => '32.73'],                                              // tanpa provinsi
            ['province_code' => '31', 'regency_code' => '32.73'],                     // bukan anak
            ['province_code' => '32.73'],                                             // panjang salah
            ['province_code' => '99'],                                                // melanggar FK (tak ada)
        ] as $bad) {
            try {
                DB::transaction(fn () => DB::table('households')->where('id', $household->id)->update($bad));
                $this->fail('seharusnya ditolak: '.json_encode($bad));
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }

        // Wilayah yang masih dipakai alamat tidak bisa dihapus (restrict).
        DB::table('households')->where('id', $household->id)->update(['province_code' => '32']);
        $this->expectException(QueryException::class);
        DB::table('ref_regions')->where('code', '32')->delete();
    }

    public function test_formulir_membuat_dan_mengubah_menampilkan_pemilih_wilayah_dan_pilihan_acuan(): void
    {
        $owner = World::user('Pemilik');
        $this->actingAs($owner)->get('/households/create')->assertOk()
            ->assertSee('Wilayah (alamat di Indonesia)', false)->assertSee('Provinsi')->assertSee('Kelurahan/Desa', false)
            ->assertSee('IDR · Rupiah', false)->assertSee('Asia/Jakarta')->assertSee('WIB');

        World::household($owner);
        $this->actingAs($owner)->get('/household/edit')->assertOk()->assertSee('regionPicker', false)->assertSee('Cari wilayah');
        $this->actingAs($owner)->get('/household')->assertOk()->assertSee('Ubah data')->assertDontSee('regionPicker', false);
    }

    public function test_backfill_mengisi_kode_dari_teks_lama_bila_cocok_tunggal_dan_idempoten(): void
    {
        $owner = World::user('Pemilik');
        $cases = [
            'cocok' => ['Jawa Barat', 'Kota Bandung', '32', '32.73'],
            'alias dki' => ['DKI Jakarta', 'Jakarta Pusat', '31', null], // "Jakarta Pusat" tidak persis = hanya provinsi
            'awalan provinsi' => ['Provinsi Jawa Barat', 'Kab. Bandung', '32', '32.04'],
            'ambigu kota/kabupaten' => ['Jawa Barat', 'Bandung', '32', null],
            'tak dikenal' => ['Negeri Antah Berantah', 'X', null, null],
            'tanpa kota' => ['Aceh', null, '11', null],
        ];
        $ids = [];
        foreach ($cases as $label => [$state, $regional]) {
            $h = World::household($owner, ['name' => $label]);
            DB::table('households')->where('id', $h->id)->update(['state' => $state, 'regional' => $regional]);
            $ids[$label] = $h->id;
        }
        // Luar Indonesia dan yang sudah terisi tidak disentuh.
        $sg = World::household($owner, ['name' => 'sg', 'country_code' => 'SG', 'timezone' => 'Asia/Singapore']);
        DB::table('households')->where('id', $sg->id)->update(['state' => 'Jawa Barat']);

        $this->artisan('family:backfill-household-regions', ['--dry-run' => true])->expectsOutputToContain('[dry-run]')->assertSuccessful();
        $this->assertSame(0, DB::table('households')->whereNotNull('province_code')->count(), 'dry-run tidak menyimpan');

        $this->artisan('family:backfill-household-regions')->expectsOutputToContain('Provinsi terisi: 5; kabupaten/kota terisi: 2; dilewati: 1')->assertSuccessful();

        foreach ($cases as $label => [, , $province, $regency]) {
            $row = DB::table('households')->where('id', $ids[$label])->first();
            $this->assertSame($province, $row->province_code, $label);
            $this->assertSame($regency, $row->regency_code, $label);
        }
        $this->assertNull(DB::table('households')->where('id', $sg->id)->value('province_code'));
        $this->assertSame('Bandung', DB::table('households')->where('id', $ids['ambigu kota/kabupaten'])->value('regional'), 'teks lama tidak diubah');
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'household.region_backfilled')->where('household_id', $ids['cocok'])->count());

        // Jalan kedua: tidak ada yang berubah lagi, tidak ada audit ganda.
        $this->artisan('family:backfill-household-regions')->expectsOutputToContain('Provinsi terisi: 0')->assertSuccessful();
        $this->assertSame(1, DB::table('audit_logs')->where('action', 'household.region_backfilled')->where('household_id', $ids['cocok'])->count());
    }
}
