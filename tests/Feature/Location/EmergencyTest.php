<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Location\Application\ConsentService;
use App\Modules\Location\Application\SharingService;
use App\Modules\Location\Models\EmergencyIncident;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationShare;
use App\Modules\Planning\Contracts\Notifier;
use Illuminate\Support\Facades\DB;
use Tests\Support\World;

final class EmergencyTest extends LocationTestCase
{
    public function test_sos_memberi_tahu_penerima_emergency_tepat_sekali_walau_berbagi_mati(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->consent($ani, $budi, $h->id, ['live', 'history']); // bukan emergency: tidak diberi tahu
        $this->assertSame(0, LocationShare::query()->count()); // berbagi langsung mati

        $this->api($ani)->postJson('/api/v1/location/sos', ['latitude' => -6.2, 'longitude' => 106.8, 'message' => 'Tolong'], $this->h($h->id))
            ->assertCreated()->assertJsonPath('incident.kind', 'sos')->assertJsonPath('incident.notified', 1)->assertJsonPath('contacts.0', 'Ayah Pemilik');

        $this->assertSame([$owner->id], $this->notifier->recipientsOf('location.sos'));
        $this->assertCount(1, EmergencyIncident::query()->get());
        $this->assertStringNotContainsString('-6.2', json_encode(array_filter($this->notifier->sent, fn ($n) => $n['type'] === 'location.sos')));
    }

    public function test_kunci_idempotensi_mencegah_insiden_dan_notifikasi_ganda(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $headers = $this->h($h->id) + ['Idempotency-Key' => 'sos-abc-123'];

        $this->api($ani)->postJson('/api/v1/location/sos', [], $headers)->assertCreated();
        $this->api($ani)->postJson('/api/v1/location/sos', [], $headers)->assertOk()->assertJsonPath('duplicate', true);

        $this->assertSame(1, EmergencyIncident::query()->count());
        $this->assertCount(1, $this->notifier->recipientsOf('location.sos'));
    }

    public function test_sos_memakai_lokasi_terakhir_bila_koordinat_tidak_dikirim(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point(-7.25, 112.75)]);
        app(SharingService::class)->stop($ani->id); // berbagi dimatikan

        $this->api($ani)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertCreated();

        $incident = EmergencyIncident::query()->firstOrFail();
        $this->assertSame('-7.2500000', $incident->latitude);
        $this->assertSame('112.7500000', $incident->longitude);
    }

    public function test_sos_tanpa_lokasi_tetap_tercatat(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();

        $this->api($ani)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertCreated()->assertJsonPath('contacts', []);
        $incident = EmergencyIncident::query()->firstOrFail();
        $this->assertNull($incident->latitude);
        $this->assertSame(0, $incident->notified_count);
    }

    public function test_koordinat_dan_pesan_insiden_terenkripsi_di_database(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->api($ani)->postJson('/api/v1/location/sos', ['latitude' => -6.2088, 'longitude' => 106.8456, 'message' => 'Mobil mogok di tol'], $this->h($h->id))->assertCreated();

        $raw = DB::table('emergency_incidents')->first();
        $this->assertStringNotContainsString('-6.2088', (string) $raw->latitude);
        $this->assertStringNotContainsString('106.8456', (string) $raw->longitude);
        $this->assertStringNotContainsString('Mobil mogok', (string) $raw->message);
    }

    public function test_izin_emergency_yang_dicabut_atau_kedaluwarsa_tidak_diberi_tahu(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->consent($ani, $budi, $h->id, ['emergency'], now()->addDay());

        app(ConsentService::class)->revoke($ani->id, $h->id, LocationPermission::query()->where('viewer_user_id', $owner->id)->firstOrFail()->id);
        $this->travel(2)->days();

        $this->api($ani)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertCreated()->assertJsonPath('incident.notified', 0);
        $this->assertSame([], $this->notifier->recipientsOf('location.sos'));
    }

    public function test_check_in_memberi_kabar_dengan_jenis_berbeda(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);

        $this->api($ani)->postJson('/api/v1/location/sos', ['kind' => 'check_in'], $this->h($h->id))->assertCreated()->assertJsonPath('incident.kind', 'check_in');
        $this->assertSame([$owner->id], $this->notifier->recipientsOf('location.check_in'));
        $this->assertSame([], $this->notifier->recipientsOf('location.sos'));
    }

    public function test_kegagalan_notifikasi_tidak_menggagalkan_insiden(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->notifier->failing = true;

        $this->api($ani)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertCreated()->assertJsonPath('incident.notified', 0);
        $this->assertSame(1, EmergencyIncident::query()->count());
    }

    public function test_penerima_menanggapi_dan_menyelesaikan_insiden(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->web($ani)->post('/location/sos', ['kind' => 'sos', 'latitude' => -6.2, 'longitude' => 106.8])->assertRedirect();
        $incident = EmergencyIncident::query()->firstOrFail();

        $this->web($owner)->get('/location')->assertOk()->assertSee('SOS')->assertSee('Buka lokasi di OpenStreetMap');
        $this->web($owner)->post('/location/incidents/'.$incident->id.'/acknowledge')->assertRedirect();
        $this->assertSame('acknowledged', $incident->refresh()->status);
        $this->assertSame($owner->id, $incident->acknowledged_by_user_id);
        $this->assertSame([$ani->id], $this->notifier->recipientsOf('location.incident_acknowledged'));

        $this->web($owner)->post('/location/incidents/'.$incident->id.'/resolve')->assertRedirect();
        $this->assertSame('resolved', $incident->refresh()->status);
        $this->assertSame($owner->id, $incident->resolved_by_user_id);

        foreach (['location.sos_raised', 'location.incident_acknowledged', 'location.incident_resolved'] as $action) {
            $this->assertTrue(DB::table('audit_logs')->where('action', $action)->exists(), $action);
        }
    }

    public function test_hanya_penerima_emergency_yang_dapat_menanggapi_dan_pemilik_boleh_menyelesaikan(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->consent($ani, $budi, $h->id, ['live']);
        $this->web($ani)->post('/location/sos', []);
        $incident = EmergencyIncident::query()->firstOrFail();

        $this->web($budi)->post('/location/incidents/'.$incident->id.'/acknowledge')->assertForbidden();
        $this->web($budi)->post('/location/incidents/'.$incident->id.'/resolve')->assertForbidden();
        $this->web($ani)->post('/location/incidents/'.$incident->id.'/acknowledge')->assertForbidden();
        $this->assertSame('open', $incident->refresh()->status);

        $this->web($ani)->post('/location/incidents/'.$incident->id.'/resolve')->assertRedirect();
        $this->assertSame('resolved', $incident->refresh()->status);
    }

    public function test_insiden_tidak_dapat_ditanggapi_dua_kali_dan_idor_antar_rumah_tangga(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->web($ani)->post('/location/sos', []);
        $incident = EmergencyIncident::query()->firstOrFail();

        $this->web($owner)->post('/location/incidents/'.$incident->id.'/acknowledge')->assertRedirect();
        $this->web($owner)->post('/location/incidents/'.$incident->id.'/acknowledge')->assertSessionHasErrors('domain');

        $other = World::household($owner, ['name' => 'Rumah Lain']);
        $this->web($owner, $other->id)->post('/location/incidents/'.$incident->id.'/resolve')->assertNotFound();
    }

    public function test_insiden_orang_lain_tidak_terlihat_tanpa_izin_emergency(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->web($ani)->post('/location/sos', ['message' => 'Rahasia insiden Ani', 'latitude' => -6.2, 'longitude' => 106.8]);

        $this->web($budi)->get('/location')->assertOk()->assertDontSee('Rahasia insiden Ani');
        $this->web($owner)->get('/location')->assertOk()->assertSee('Rahasia insiden Ani');
    }

    public function test_sos_dibatasi_rate_limit_api(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->api($ani);
        $last = null;
        for ($i = 0; $i < 11; $i++) {
            $last = $this->postJson('/api/v1/location/sos', [], $this->h($h->id));
        }
        $last->assertStatus(429);
    }

    public function test_sos_tetap_berjalan_bila_notifier_belum_terpasang(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani] = $this->family();
        $this->consent($ani, $owner, $h->id, ['emergency']);
        $this->app->forgetInstance(Notifier::class);
        $this->app->offsetUnset(Notifier::class);

        $this->api($ani)->postJson('/api/v1/location/sos', [], $this->h($h->id))->assertCreated();
        $this->assertSame(1, EmergencyIncident::query()->count());
    }
}
