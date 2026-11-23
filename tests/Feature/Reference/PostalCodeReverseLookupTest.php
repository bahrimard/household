<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Reference\Contracts\PostalCodeDirectory;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\FeatureTestCase;
use Tests\Support\PostalCodeFixture;
use Tests\Support\RegionFixture;
use Tests\Support\World;

/** Pencarian terbalik kode pos → kelurahan/desa lengkap dengan rantai wilayah (web dan API). Data kode pos PALSU. */
final class PostalCodeReverseLookupTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
        PostalCodeFixture::load([
            ...PostalCodeFixture::ROWS,
            ['32.73.01.1001', '99010'],   // 99010: dua kelurahan, satu kecamatan (hanya tingkat kelurahan yang ambigu)
            ['32.73.01.1002', '99010'],
            ['32.73.01.1001', '99020'],   // 99020: dua kota/kabupaten berbeda (ambigu sejak tingkat kota/kabupaten)
            ['32.04.01.2001', '99020'],
        ]);
    }

    public function test_kode_pos_unik_mengembalikan_satu_kelurahan_dengan_rantai_kode_dan_nama(): void
    {
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/postal-codes/99001')->assertOk()
            ->assertExactJson(['data' => [[
                'postal_code' => '99001',
                'village_code' => '32.73.01.1002',
                'label' => 'Isola, Sukasari, Kota Bandung, Jawa Barat',
                'path_codes' => ['32', '32.73', '32.73.01', '32.73.01.1002'],
                'path_names' => ['Jawa Barat', 'Kota Bandung', 'Sukasari', 'Isola'],
            ]], 'meta' => ['postal_code' => '99001', 'total' => 1, 'limit' => 100, 'truncated' => false]]);
    }

    public function test_satu_kode_pos_banyak_kelurahan_hanya_tingkat_terakhir_berbeda(): void
    {
        $this->actingAs(World::user('Budi'));

        $rows = $this->getJson('/reference/postal-codes/99010')->assertOk()->json('data');

        $this->assertCount(2, $rows);
        $this->assertSame(['32.73.01.1001', '32.73.01.1002'], array_column($rows, 'village_code'), 'urut kode wilayah');
        foreach ($rows as $row) {
            $this->assertSame(['32', '32.73', '32.73.01'], array_slice($row['path_codes'], 0, 3), 'tiga tingkat teratas sama pada semua kecocokan');
        }
        $this->assertSame(['Gegerkalong', 'Isola'], array_column(array_column($rows, 'path_names'), 3));
    }

    public function test_satu_kode_pos_lintas_kota_kabupaten_membawa_rantai_masing_masing(): void
    {
        $this->actingAs(World::user('Budi'));

        $rows = $this->getJson('/reference/postal-codes/99020')->assertOk()->json('data');

        $this->assertCount(2, $rows);
        $this->assertEqualsCanonicalizing(['32.04', '32.73'], array_column(array_column($rows, 'path_codes'), 1));
        $this->assertEqualsCanonicalizing(['Kabupaten Bandung', 'Kota Bandung'], array_column(array_column($rows, 'path_names'), 1));
    }

    public function test_kode_pos_tidak_dikenal_menghasilkan_daftar_kosong_bukan_galat(): void
    {
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/postal-codes/00000')->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['postal_code' => '00000', 'total' => 0, 'limit' => 100, 'truncated' => false]]);
    }

    public function test_masukan_bukan_lima_digit_atau_limit_di_luar_batas_ditolak_422(): void
    {
        $this->actingAs(World::user('Budi'));

        foreach (['1234', '123456', 'abcde', '9900a', '99 01'] as $bad) {
            $this->getJson('/reference/postal-codes/'.rawurlencode($bad))->assertStatus(422)->assertJsonValidationErrors('postal');
        }
        $this->getJson('/reference/postal-codes/99010?limit=0')->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->getJson('/reference/postal-codes/99010?limit=201')->assertStatus(422)->assertJsonValidationErrors('limit');
        $this->getJson('/reference/postal-codes/99010?limit=abc')->assertStatus(422)->assertJsonValidationErrors('limit');
    }

    public function test_input_berbau_injeksi_tidak_pernah_sampai_ke_query(): void
    {
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/postal-codes/'.rawurlencode("99001' OR '1'='1"))->assertStatus(422);
        $this->assertSame([], app(PostalCodeDirectory::class)->villagesFor("99001' OR '1'='1"));
    }

    public function test_limit_memotong_hasil_dan_menandai_terpotong_dengan_total_sebenarnya(): void
    {
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/postal-codes/99010?limit=1')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total', 2)
            ->assertJsonPath('meta.limit', 1)
            ->assertJsonPath('meta.truncated', true);
    }

    public function test_kelurahan_nonaktif_tidak_ikut_dalam_hasil(): void
    {
        DB::table('ref_regions')->where('code', '32.73.01.1002')->update(['is_active' => false, 'deactivated_at' => now()]);
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/postal-codes/99001')->assertOk()->assertJsonPath('data', []);
        $this->getJson('/reference/postal-codes/99010')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_api_sanctum_sama_dengan_web(): void
    {
        Sanctum::actingAs(World::user('Api'));

        $this->getJson('/api/v1/reference/postal-codes/99010')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('meta.total', 2);
        $this->getJson('/api/v1/reference/postal-codes/1234')->assertStatus(422);
    }

    public function test_tamu_dan_akun_tidak_aktif_ditolak(): void
    {
        $this->getJson('/api/v1/reference/postal-codes/99001')->assertUnauthorized();
        $this->get('/reference/postal-codes/99001')->assertRedirect('/login');

        $user = World::user('Dibekukan');
        $user->forceFill(['status' => 'suspended'])->save();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/reference/postal-codes/99001')->assertForbidden();
    }

    public function test_ada_indeks_pada_kolom_kode_pos(): void
    {
        $indexes = DB::select("select indexdef from pg_indexes where tablename = 'ref_postal_codes' and indexname = 'ref_postal_codes_postal_code_idx'");

        $this->assertCount(1, $indexes);
        $this->assertStringContainsString('(postal_code)', $indexes[0]->indexdef);
    }
}
