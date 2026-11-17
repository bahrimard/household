<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Location\Models\LocationPermission;
use Tests\Support\World;

/** Skenario D (PRD §19.4), bagian lokasi: liburan keluarga, lokasi dibagikan dengan persetujuan. */
final class ScenarioDLocationTest extends LocationTestCase
{
    public function test_liburan_keluarga_berbagi_lokasi_dengan_persetujuan_lalu_dicabut(): void
    {
        $ayah = World::user('Ayah Liburan');
        $household = World::household($ayah, ['name' => 'Liburan Bali']);
        $ibu = World::member($household, $ayah, 'member', 'Ibu Liburan');
        $anak = $this->child($household, $ayah, 'Anak Liburan');

        // Ibu membagikan lokasi langsung kepada Ayah selama 4 jam, dengan persetujuan eksplisit.
        $this->web($ibu)->post('/location/consents', ['viewer_user_id' => $ayah->id, 'scopes' => ['live', 'emergency'], 'duration' => '1', 'consent' => '1'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->web($ibu)->post('/location/share', ['precision' => 'exact', 'duration' => '240'])->assertRedirect();
        $this->web($ibu)->postJson('/location/ping', ['records' => [$this->point(-8.65, 115.2167)]])->assertOk();

        // Wali (Ayah) memberi persetujuan atas nama anak untuk dilihat Ibu.
        $this->web($ayah)->post('/location/consents', ['subject_user_id' => $anak->id, 'viewer_user_id' => $ibu->id, 'scopes' => ['live'], 'duration' => '7', 'consent' => '1'])
            ->assertRedirect();

        // Ayah melihat lokasi Ibu di halaman dan lewat API; Anak belum berbagi sehingga tidak ada titik.
        $this->web($ayah)->get('/location')->assertOk()->assertSee('Ibu Liburan')->assertSee('Buka di OpenStreetMap');
        $this->api($ayah)->getJson('/api/v1/location/family', $this->h($household->id))->assertJsonPath('data.0.latitude', -8.65);
        $this->api($ibu)->getJson('/api/v1/location/family', $this->h($household->id))->assertJsonPath('data.0.sharing', false);

        // Ibu mencabut: akses Ayah berhenti seketika.
        $permission = LocationPermission::query()->where('subject_user_id', $ibu->id)->where('scope', 'live')->firstOrFail();
        $this->web($ibu)->delete('/location/consents/'.$permission->id)->assertRedirect();
        $this->api($ayah)->getJson('/api/v1/location/family', $this->h($household->id))->assertJsonCount(0, 'data');

        // Darurat tetap bekerja lewat izin emergency yang terpisah.
        $this->web($ibu)->post('/location/sos', ['latitude' => -8.65, 'longitude' => 115.2167])->assertRedirect();
        $this->assertSame([$ayah->id], $this->notifier->recipientsOf('location.sos'));
    }
}
