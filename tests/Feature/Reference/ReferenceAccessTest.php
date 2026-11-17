<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use App\Modules\Access\Contracts\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\FeatureTestCase;
use Tests\Support\RegionFixture;
use Tests\Support\World;

/** Otorisasi endpoint acuan: deny-by-default untuk tamu, akun tak aktif, dan e-mail belum diverifikasi (web dan API). */
final class ReferenceAccessTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
    }

    /** @return list<string> */
    private function apiPaths(): array
    {
        return [
            '/api/v1/reference/regions', '/api/v1/reference/regions/32.73', '/api/v1/reference/countries', '/api/v1/reference/currencies',
            '/api/v1/reference/timezones', '/api/v1/reference/languages', '/api/v1/reference/values/gender', '/api/v1/reference/datasets',
        ];
    }

    public function test_tamu_ditolak_di_web_dan_api(): void
    {
        $this->get('/reference')->assertRedirect('/login');
        $this->get('/reference/regions')->assertRedirect('/login');
        foreach ($this->apiPaths() as $path) {
            $this->getJson($path)->assertUnauthorized();
        }
    }

    public function test_akun_tidak_aktif_ditolak_walau_punya_sesi_atau_token(): void
    {
        $user = World::user('Dibekukan');
        $user->forceFill(['status' => 'suspended'])->save();

        // Web: sesi akun tak aktif diakhiri middleware dan dialihkan keluar (tidak pernah sampai ke data).
        $this->actingAs($user)->get('/reference')->assertRedirect();
        $this->actingAs($user)->get('/reference/regions')->assertRedirect();
        app('auth')->forgetGuards();

        Sanctum::actingAs($user);
        foreach ($this->apiPaths() as $path) {
            $this->getJson($path)->assertForbidden();
        }
    }

    public function test_email_belum_terverifikasi_ditolak(): void
    {
        $user = World::user('Belum Verifikasi');
        $user->forceFill(['email_verified_at' => null])->save();

        $this->actingAs($user)->getJson('/reference/regions')->assertForbidden();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/reference/countries')->assertForbidden();
    }

    public function test_izin_reference_view_terdaftar_untuk_semua_peran_bawaan(): void
    {
        $granted = DB::table('role_permissions as rp')
            ->join('roles as r', 'r.id', '=', 'rp.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('p.key', 'reference.view')->pluck('r.key')->sort()->values()->all();

        $this->assertSame(collect(PermissionSeeder::ROLES)->sort()->values()->all(), $granted);
        $this->assertSame(0, DB::table('permissions')->where('key', 'like', 'reference.%')->where('key', '<>', 'reference.view')->count(), 'tidak ada izin tulis: data resmi hanya berubah lewat perintah operasi');
    }

    public function test_semua_peran_boleh_membaca_dan_tidak_butuh_rumah_tangga(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $users = ['owner' => $owner];
        foreach (['admin', 'member', 'child', 'external'] as $role) {
            $users[$role] = World::member($household, $owner, $role);
        }
        $loner = World::user('Tanpa Rumah Tangga');

        foreach ($users + ['loner' => $loner] as $role => $user) {
            $this->actingAs($user)->getJson('/reference/regions')->assertOk()->assertJsonCount(3, 'data');
            $this->actingAs($user)->get('/reference')->assertOk()->assertSee('Katalog dataset', false);
        }
    }

    public function test_api_wilayah_provinsi_anak_pencarian_dan_detail(): void
    {
        Sanctum::actingAs(World::user('Klien API'));

        $this->getJson('/api/v1/reference/regions')->assertOk()
            ->assertJsonPath('data.0.code', '11')->assertJsonPath('data.1.name', 'Daerah Khusus Ibukota Jakarta');
        $this->getJson('/api/v1/reference/regions?parent=32')->assertOk()
            ->assertJsonPath('data.0.code', '32.04')->assertJsonPath('data.0.kind', 'kabupaten')->assertJsonPath('data.1.kind', 'kota');
        $this->getJson('/api/v1/reference/regions?q=isola')->assertOk()
            ->assertJsonPath('data.0.label', 'Isola, Sukasari, Kota Bandung, Jawa Barat')
            ->assertJsonPath('data.0.path_codes', ['32', '32.73', '32.73.01', '32.73.01.1002']);
        $this->getJson('/api/v1/reference/regions/32.73.01')->assertOk()
            ->assertJsonPath('data.label', 'Sukasari, Kota Bandung, Jawa Barat')->assertJsonCount(3, 'data.path');
        $this->getJson('/api/v1/reference/regions/32.99')->assertNotFound();
        $this->getJson('/api/v1/reference/regions/abc')->assertNotFound();
    }

    public function test_api_menolak_parameter_tidak_sah_dengan_422(): void
    {
        Sanctum::actingAs(World::user('Klien API'));

        foreach (['parent=abc', "parent=32'--", 'q=a', 'q='.str_repeat('x', 61), 'q=ab&level=9', 'q=ab&under=zz', 'q=ab&limit=999', 'parent[]=32'] as $query) {
            $this->getJson('/api/v1/reference/regions?'.$query)->assertStatus(422);
        }
        $this->getJson('/api/v1/reference/timezones?country=INDONESIA')->assertStatus(422);
        $this->getJson('/api/v1/reference/timezones?country=1d')->assertStatus(422);
    }

    public function test_api_daftar_acuan_non_wilayah(): void
    {
        Sanctum::actingAs(World::user('Klien API'));

        $this->getJson('/api/v1/reference/countries')->assertOk()->assertJsonCount(249, 'data')
            ->assertJsonFragment(['alpha2' => 'ID', 'alpha3' => 'IDN', 'name' => 'Indonesia']);
        $this->getJson('/api/v1/reference/currencies')->assertOk()->assertJsonFragment(['code' => 'IDR', 'minor_unit' => 2])
            ->assertJsonMissing(['code' => 'XAU']);
        $this->getJson('/api/v1/reference/currencies?all=1')->assertOk()->assertJsonFragment(['code' => 'XAU']);
        $this->getJson('/api/v1/reference/timezones?country=id')->assertOk()->assertJsonCount(4, 'data');
        $this->getJson('/api/v1/reference/languages?supported=1')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson('/api/v1/reference/values/gender')->assertOk()->assertJsonPath('data.0.code', 'male');
        $this->getJson('/api/v1/reference/values/blood_type')->assertOk()->assertJsonCount(9, 'data');
        $this->getJson('/api/v1/reference/datasets')->assertOk()->assertJsonCount(10, 'data')
            ->assertJsonFragment(['key' => 'regions', 'verification' => 'secondary']);
    }

    public function test_set_nilai_tidak_dikenal_atau_bukan_acuan_dijawab_404(): void
    {
        Sanctum::actingAs(World::user('Klien API'));

        foreach (['tidak_ada', 'users', 'permissions', 'role_permissions', 'Gender', '..%2F..%2Fenv'] as $set) {
            $this->getJson('/api/v1/reference/values/'.$set)->assertNotFound();
        }
    }

    public function test_respons_bersifat_privat_dan_dapat_di_cache_klien_sebentar(): void
    {
        Sanctum::actingAs(World::user('Klien API'));

        $cache = (string) $this->getJson('/api/v1/reference/countries')->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringContainsString('max-age=300', $cache);
        $this->assertStringNotContainsString('public', $cache);
    }

    public function test_halaman_katalog_menampilkan_sumber_lisensi_dan_status(): void
    {
        $this->actingAs(World::user('Pembaca'))->get('/reference')->assertOk()
            ->assertSee('Wilayah administrasi Indonesia')
            ->assertSee('cahyadsn/wilayah')
            ->assertSee('Sumber sekunder')
            ->assertSee('Belum diverifikasi')
            ->assertSee('Cari wilayah');
    }
}
