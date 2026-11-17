<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Location\Application\SharingService;
use App\Modules\Location\Models\LocationRecord;
use App\Modules\Location\Models\LocationShare;
use App\Shared\Domain\DomainRuleViolation;
use App\Shared\Support\NavRegistry;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\World;

final class SharingTest extends LocationTestCase
{
    public function test_rekaman_ditolak_bila_tidak_ada_sesi_berbagi_aktif(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();

        $this->api($ani)->postJson('/api/v1/location', ['records' => [$this->point()]], $this->h($h->id))
            ->assertStatus(422)->assertJsonValidationErrors('share');
        $this->assertSame(0, LocationRecord::query()->count());
    }

    public function test_koordinat_terenkripsi_di_database(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);
        $this->ingest($ani, $h->id, [$this->point(-6.2088, 106.8456)]);

        $raw = DB::table('location_records')->first();
        $this->assertStringNotContainsString('-6.2088', (string) $raw->latitude);
        $this->assertStringNotContainsString('106.8456', (string) $raw->longitude);
        $this->assertGreaterThan(40, strlen((string) $raw->latitude));

        $model = LocationRecord::query()->firstOrFail();
        $this->assertSame('-6.2088000', $model->latitude);
        $this->assertSame('106.8456000', $model->longitude);
        // Disembunyikan dari serialisasi tak sengaja.
        $this->assertArrayNotHasKey('latitude', $model->toArray());
    }

    public function test_presisi_perkiraan_membulatkan_koordinat_saat_disimpan(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, 'approx');
        $this->ingest($ani, $h->id, [$this->point(-6.208812, 106.845634)]);

        $record = LocationRecord::query()->firstOrFail();
        $this->assertSame('-6.2100000', $record->latitude);
        $this->assertSame('106.8500000', $record->longitude);
        $this->assertGreaterThanOrEqual(1000.0, $record->accuracy_m);
    }

    public function test_tanpa_riwayat_hanya_titik_terbaru_disimpan_dengan_riwayat_semua_disimpan(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();

        $this->share($ani, $h->id, history: false);
        $this->ingest($ani, $h->id, [$this->point(-6.1, 106.1, now()->subSeconds(30)), $this->point(-6.2, 106.2, now()->subSeconds(10))]);
        $this->assertSame(1, LocationRecord::query()->where('user_id', $ani->id)->count());
        $this->assertSame('-6.2000000', LocationRecord::query()->firstOrFail()->latitude);

        $this->share($budi, $h->id, history: true);
        $this->ingest($budi, $h->id, [$this->point(-6.1, 106.1, now()->subSeconds(30)), $this->point(-6.2, 106.2, now()->subSeconds(10))]);
        $this->assertSame(2, LocationRecord::query()->where('user_id', $budi->id)->count());
    }

    public function test_pengiriman_ulang_batch_tidak_menggandakan_data(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, history: true);
        $at = now()->subMinute();

        $first = $this->ingest($ani, $h->id, [$this->point(-6.2, 106.8, $at)]);
        $second = $this->ingest($ani, $h->id, [$this->point(-6.2, 106.8, $at)]);

        $this->assertSame(['accepted' => 1, 'skipped' => 0], $first);
        $this->assertSame(['accepted' => 0, 'skipped' => 1], $second);
        $this->assertSame(1, LocationRecord::query()->count());
    }

    public function test_titik_basi_masa_depan_atau_sebelum_sesi_dilewati(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, history: true);

        $result = $this->ingest($ani, $h->id, [
            $this->point(-6.2, 106.8, now()->subDays(8)),
            $this->point(-6.2, 106.8, now()->addHour()),
            $this->point(-6.2, 106.8, now()->subHour()),   // sebelum sesi dimulai
            $this->point(-6.3, 106.9, now()),
        ]);

        $this->assertSame(['accepted' => 1, 'skipped' => 3], $result);
    }

    public function test_validasi_koordinat_dan_batas_batch_api(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);

        $this->api($ani)->postJson('/api/v1/location', ['records' => [['latitude' => 91, 'longitude' => 10]]], $this->h($h->id))->assertStatus(422);
        $this->api($ani)->postJson('/api/v1/location', ['records' => [['latitude' => 'abc', 'longitude' => 10]]], $this->h($h->id))->assertStatus(422);
        $this->api($ani)->postJson('/api/v1/location', ['records' => []], $this->h($h->id))->assertStatus(422);
        $this->api($ani)->postJson('/api/v1/location', ['records' => array_fill(0, 101, $this->point())], $this->h($h->id))->assertStatus(422);
        $this->assertSame(0, LocationRecord::query()->count());
    }

    public function test_api_menerima_batch_dan_mencatat_perangkat_dari_token(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $deviceId = (string) Str::uuid();
        $token = $ani->createToken('device:'.$deviceId, ['*'])->plainTextToken;
        app('auth')->forgetGuards();

        $this->withToken($token)->postJson('/api/v1/location/share', ['precision' => 'exact', 'duration' => '60', 'save_history' => true], $this->h($h->id))
            ->assertCreated();
        app('auth')->forgetGuards();
        $this->withToken($token)->postJson('/api/v1/location', ['records' => [$this->point(), $this->point(-6.3, 106.9, now()->addSecond())]], $this->h($h->id))
            ->assertStatus(202)->assertJson(['accepted' => 2, 'skipped' => 0]);

        $this->assertSame($deviceId, LocationRecord::query()->firstOrFail()->device_id);
        $this->assertSame($deviceId, LocationShare::query()->firstOrFail()->device_id);
    }

    public function test_api_ingest_dibatasi_rate_limit(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);
        $this->api($ani);

        $last = null;
        for ($i = 0; $i < 31; $i++) {
            $last = $this->postJson('/api/v1/location', ['records' => [$this->point(-6.2, 106.8, now()->addSeconds($i))]], $this->h($h->id));
        }
        $last->assertStatus(429);
    }

    public function test_sesi_berbatas_waktu_berakhir_dan_rekaman_ditolak(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id);
        $this->share($ani, $h->id, minutes: 15);
        $this->ingest($ani, $h->id, [$this->point()]);
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonPath('data.0.sharing', true);

        $this->travel(20)->minutes();
        $this->api($budi)->getJson('/api/v1/location/family', $this->h($h->id))->assertJsonPath('data.0.sharing', false)->assertJsonPath('data.0.latitude', null);

        $this->expectException(DomainRuleViolation::class);
        $this->ingest($ani, $h->id, [$this->point()]);
    }

    public function test_satu_sesi_aktif_per_pengguna_dan_stop_menghentikan_penerimaan(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);
        $this->share($ani, $h->id, 'approx');

        $this->assertSame(1, LocationShare::query()->where('user_id', $ani->id)->where('status', 'active')->count());
        $this->assertSame(2, LocationShare::query()->where('user_id', $ani->id)->count());

        $this->web($ani)->delete('/location/share')->assertRedirect();
        $this->assertSame(0, LocationShare::query()->where('status', 'active')->count());
        $this->api($ani)->postJson('/api/v1/location', ['records' => [$this->point()]], $this->h($h->id))->assertStatus(422);
        $this->assertTrue(DB::table('audit_logs')->where('action', 'location.share_stopped')->exists());
    }

    public function test_mulai_berbagi_lewat_web_memerlukan_durasi_eksplisit_yang_valid(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();

        $this->web($ani)->post('/location/share', ['precision' => 'exact', 'duration' => '7'])->assertSessionHasErrors('duration');
        $this->web($ani)->post('/location/share', ['precision' => 'salah', 'duration' => '60'])->assertSessionHasErrors('precision');
        $this->web($ani)->post('/location/share', ['precision' => 'exact', 'duration' => 'continuous'])->assertRedirect();

        $share = LocationShare::query()->firstOrFail();
        $this->assertNull($share->expires_at);
        $this->assertTrue($share->isLive());
    }

    public function test_ping_web_menerima_titik_dari_tab_terbuka(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id);

        $this->web($ani)->postJson('/location/ping', ['records' => [$this->point()]])->assertOk()->assertJson(['accepted' => 1]);
    }

    public function test_halaman_location_menampilkan_catatan_pwa_dan_status_berbagi(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->web($ani)->get('/location')->assertOk()->assertSee('tidak dapat melacak lokasi di latar belakang')->assertSee('Mulai berbagi lokasi');

        $this->share($ani, $h->id);
        $this->web($ani)->get('/location')->assertOk()->assertSee('Sedang berbagi')->assertSee('Hentikan berbagi');
    }

    public function test_peran_external_tidak_dapat_membuka_halaman_atau_berbagi(): void
    {
        ['household' => $h, 'owner' => $owner] = $this->family();
        $external = World::member($h, $owner, 'external', 'Kakek Luar');

        $this->web($external)->get('/location')->assertForbidden();
        $this->api($external)->postJson('/api/v1/location/share', ['precision' => 'exact', 'duration' => '60'], $this->h($h->id))->assertForbidden();
    }

    public function test_navigasi_keluarga_aman_terdaftar_untuk_yang_berizin(): void
    {
        $item = app(NavRegistry::class)->all()['location'] ?? null;

        $this->assertNotNull($item);
        $this->assertSame('Keluarga Aman', $item['label']);
        $this->assertSame(85, $item['order']);
        $this->assertSame('location.share', $item['permission']);
        $this->assertSame('location.index', $item['route']);
    }

    public function test_status_berbagi_dibaca_lewat_service_saat_kedaluwarsa_ditandai(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, minutes: 15);
        $this->travel(30)->minutes();

        $this->assertNull(app(SharingService::class)->current($ani->id, $h->id));
        $this->assertSame('expired', LocationShare::query()->firstOrFail()->status);
    }
}
