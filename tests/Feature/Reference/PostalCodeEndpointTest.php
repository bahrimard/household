<?php

declare(strict_types=1);

namespace Tests\Feature\Reference;

use Laravel\Sanctum\Sanctum;
use Tests\FeatureTestCase;
use Tests\Support\PostalCodeFixture;
use Tests\Support\RegionFixture;
use Tests\Support\World;

/** Endpoint kode pos per kelurahan/desa (web dan API). Data kode pos pada tes ini PALSU. */
final class PostalCodeEndpointTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
        PostalCodeFixture::load();
    }

    public function test_web_mengembalikan_satu_banyak_atau_nol_kode_pos(): void
    {
        $this->actingAs(World::user('Budi'));

        $this->getJson('/reference/regions/32.73.01.1002/postal-codes')->assertOk()->assertExactJson(['data' => ['99001']]);
        $this->getJson('/reference/regions/32.73.01.1001/postal-codes')->assertOk()->assertExactJson(['data' => ['99002', '99003']]);
        $this->getJson('/reference/regions/32.04.01.2001/postal-codes')->assertOk()->assertExactJson(['data' => []]);
    }

    public function test_api_sanctum_sama_dengan_web(): void
    {
        Sanctum::actingAs(World::user('Api'));

        $this->getJson('/api/v1/reference/regions/32.73.01.1001/postal-codes')->assertOk()->assertExactJson(['data' => ['99002', '99003']]);
    }

    public function test_kode_bukan_kelurahan_tak_dikenal_atau_rusak_menghasilkan_404(): void
    {
        $this->actingAs(World::user('Budi'));

        foreach (['32.73', '32', '32.73.01', '32.73.01.9999', 'abc', '32.73.01.1001%27%20OR%20%271%27=%271'] as $code) {
            $this->getJson('/reference/regions/'.$code.'/postal-codes')->assertNotFound();
        }
    }

    public function test_tamu_dan_akun_tidak_aktif_ditolak(): void
    {
        $this->getJson('/api/v1/reference/regions/32.73.01.1002/postal-codes')->assertUnauthorized();
        $this->get('/reference/regions/32.73.01.1002/postal-codes')->assertRedirect('/login');

        $user = World::user('Dibekukan');
        $user->forceFill(['status' => 'suspended'])->save();
        Sanctum::actingAs($user);
        $this->getJson('/api/v1/reference/regions/32.73.01.1002/postal-codes')->assertForbidden();
    }
}
