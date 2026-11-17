<?php

declare(strict_types=1);

namespace Tests\Feature\Family;

use Tests\FeatureTestCase;
use Tests\Support\World;

/** Halaman tampilan (hanya baca) lebih dulu; ubah data lewat halaman terpisah. */
final class ViewFirstPagesTest extends FeatureTestCase
{
    public function test_halaman_rumah_tangga_hanya_baca_dan_form_ubah_ada_di_halaman_sendiri(): void
    {
        $owner = World::user('Pemilik');
        World::household($owner, ['name' => 'Keluarga Contoh', 'description' => 'Rumah kami']);

        $this->actingAs($owner)->get('/household')->assertOk()
            ->assertSee('Rumah kami')->assertSee('Ubah data')
            ->assertDontSee('name="timezone"', false);

        $this->actingAs($owner)->get('/household/edit')->assertOk()
            ->assertSee('name="timezone"', false)->assertSee('Simpan perubahan');

        $this->actingAs($owner)->put('/household', ['name' => 'Nama Baru', 'country_code' => 'ID', 'timezone' => 'Asia/Jakarta'])
            ->assertRedirect(route('household.show'));
    }

    public function test_anggota_biasa_tidak_melihat_tombol_ubah_dan_ditolak_di_halaman_edit(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $member = World::member($household, $owner, 'member', 'Anggota Biasa');

        $this->actingAs($member)->get('/household')->assertOk()->assertDontSee('Ubah data');
        $this->actingAs($member)->get('/household/edit')->assertForbidden();
    }

    public function test_halaman_keluarga_menampilkan_ringkasan_dan_susunan_anggota(): void
    {
        $owner = World::user('Pemilik Utama');
        $household = World::household($owner, ['description' => 'Keluarga besar kami']);
        World::member($household, $owner, 'member', 'Siti Anggota');

        $this->actingAs($owner)->get('/family')->assertOk()
            ->assertSee('Anggota rumah tangga')->assertSee('Susunan anggota')
            ->assertSee('Keluarga besar kami')->assertSee('Siti Anggota')->assertSee('Pemilik Utama');
    }

    public function test_profil_person_hanya_baca_dan_privasi_tetap_dijaga(): void
    {
        $owner = World::user('Pemilik');
        $household = World::household($owner);
        $siti = World::member($household, $owner, 'member', 'Siti Anggota');
        $stranger = World::user('Orang Asing');
        World::household($stranger, ['name' => 'Rumah Lain']);

        $this->actingAs($owner)->get('/family/persons/'.World::personId($siti))->assertOk()
            ->assertSee('Siti Anggota')->assertSee('Ubah data')->assertSee('Lihat pohon');

        $this->actingAs($stranger)->get('/family/persons/'.World::personId($siti))->assertForbidden();
    }
}
