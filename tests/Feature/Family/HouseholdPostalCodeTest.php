<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use App\Modules\Family\Models\Household;
use Tests\FeatureTestCase;
use Tests\Support\PostalCodeFixture;
use Tests\Support\RegionFixture;
use Tests\Support\World;

/**
 * Kode pos otomatis di formulir rumah tangga. Pengisian otomatis berjalan di browser (postal-code-field.js);
 * di sini diuji kontrak sisi server: formulir memuat isian dan endpoint, data endpoint, dan isian manual tetap tersimpan.
 * Data kode pos PALSU.
 */
final class HouseholdPostalCodeTest extends FeatureTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RegionFixture::load();
        PostalCodeFixture::load();
    }

    /** @return array<string, string> */
    private function form(array $extra = []): array
    {
        return $extra + [
            'name' => 'Keluarga Pos', 'country_code' => 'ID', 'base_currency' => 'IDR', 'timezone' => 'Asia/Jakarta',
            'province_code' => '32', 'regency_code' => '32.73', 'district_code' => '32.73.01', 'village_code' => '32.73.01.1001',
        ];
    }

    public function test_formulir_buat_dan_ubah_memuat_isian_kode_pos_dan_endpoint_pencarian(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->get('/households/create')->assertOk()
            ->assertSee('name="postal_code"', false)
            ->assertSee('postalCodeField', false)
            ->assertSee('postal-codes', false);

        $this->actingAs($user)->post('/households', $this->form(['postal_code' => '12345']))->assertSessionHasNoErrors();
        $h = Household::query()->where('name', 'Keluarga Pos')->firstOrFail();
        $this->assertSame('12345', $h->postal_code);

        $this->actingAs($user)->get('/household/edit')->assertOk()
            ->assertSee('name="postal_code"', false)
            ->assertSee('12345', false)
            ->assertSee('postalCodeField', false);
    }

    public function test_pilihan_tersedia_untuk_kelurahan_terpilih_dan_isian_manual_di_luar_pilihan_tetap_sah(): void
    {
        $user = World::user('Budi');

        $this->actingAs($user)->getJson('/reference/regions/32.73.01.1001/postal-codes')->assertOk()->assertJsonCount(2, 'data');

        $this->actingAs($user)->post('/households', $this->form(['name' => 'Manual', 'postal_code' => '99002']))->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/households', $this->form(['name' => 'Bebas', 'postal_code' => '40000']))->assertSessionHasNoErrors();
        $this->actingAs($user)->post('/households', $this->form(['name' => 'Kosong']))->assertSessionHasNoErrors();

        $this->assertSame('40000', Household::query()->where('name', 'Bebas')->value('postal_code'));
        $this->assertNull(Household::query()->where('name', 'Kosong')->value('postal_code'));
    }
}
