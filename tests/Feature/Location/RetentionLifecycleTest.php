<?php

declare(strict_types=1);

namespace Tests\Feature\Location;

use App\Modules\Identity\Application\AccountLifecycle;
use App\Modules\Identity\Contracts\PersonalDataExporter;
use App\Modules\Location\Application\RetentionService;
use App\Modules\Location\Infrastructure\LocationDataExporter;
use App\Modules\Location\Models\EmergencyIncident;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use App\Modules\Location\Models\LocationSetting;
use App\Modules\Location\Models\LocationShare;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

final class RetentionLifecycleTest extends LocationTestCase
{
    private function oldRecord(string $userId, string $householdId, string $shareId, int $daysAgo): void
    {
        LocationRecord::query()->create([
            'household_id' => $householdId, 'user_id' => $userId, 'share_id' => $shareId,
            'latitude' => '-6.2000000', 'longitude' => '106.8000000', 'recorded_at' => now()->subDays($daysAgo),
        ]);
    }

    public function test_purge_menghapus_rekaman_lewat_masa_simpan_default_30_hari(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $this->share($ani, $h->id, history: true);
        $shareId = LocationShare::query()->firstOrFail()->id;
        $this->oldRecord($ani->id, $h->id, $shareId, 45);
        $this->oldRecord($ani->id, $h->id, $shareId, 10);

        $this->artisan('location:purge-old')->assertSuccessful();

        $this->assertSame(1, LocationRecord::query()->count());
        $this->assertTrue(LocationRecord::query()->firstOrFail()->recorded_at->gt(now()->subDays(30)));
        $this->assertTrue(DB::table('audit_logs')->where('action', 'location.retention_purged')->exists());
    }

    public function test_purge_menghormati_masa_simpan_per_pengguna(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->share($ani, $h->id, history: true);
        $this->share($budi, $h->id, history: true);
        $aniShare = LocationShare::query()->where('user_id', $ani->id)->value('id');
        $budiShare = LocationShare::query()->where('user_id', $budi->id)->value('id');
        LocationSetting::query()->create(['user_id' => $ani->id, 'retention_days' => 3]);
        LocationSetting::query()->create(['user_id' => $budi->id, 'retention_days' => 90]);
        foreach ([$aniShare => $ani, $budiShare => $budi] as $shareId => $user) {
            $this->oldRecord($user->id, $h->id, (string) $shareId, 5);
            $this->oldRecord($user->id, $h->id, (string) $shareId, 1);
        }

        $result = app(RetentionService::class)->purge();

        $this->assertSame(1, $result['records']);
        $this->assertSame(1, LocationRecord::query()->where('user_id', $ani->id)->count());
        $this->assertSame(2, LocationRecord::query()->where('user_id', $budi->id)->count());
    }

    public function test_purge_idempoten_membersihkan_insiden_lama_dan_menutup_sesi_kedaluwarsa(): void
    {
        ['household' => $h, 'ani' => $ani] = $this->family();
        $incident = EmergencyIncident::query()->create([
            'household_id' => $h->id, 'user_id' => $ani->id, 'kind' => 'sos', 'latitude' => '-6.2', 'longitude' => '106.8', 'message' => 'lama',
        ]);
        DB::table('emergency_incidents')->where('id', $incident->id)->update(['created_at' => now()->subDays(60)]);
        $share = LocationShare::query()->create([
            'household_id' => $h->id, 'user_id' => $ani->id, 'status' => 'active', 'started_at' => now()->subDays(2), 'expires_at' => now()->subDay(),
        ]);

        $first = app(RetentionService::class)->purge();
        $second = app(RetentionService::class)->purge();

        $this->assertSame(1, $first['incidents_scrubbed']);
        $this->assertSame(1, $first['shares_expired']);
        $this->assertSame(['records' => 0, 'incidents_scrubbed' => 0, 'shares_expired' => 0], $second);
        $incident->refresh();
        $this->assertNull($incident->latitude);
        $this->assertNull($incident->message);
        $this->assertNotNull($incident->scrubbed_at);
        $this->assertSame('sos', $incident->kind); // jejak kejadian tetap
        $this->assertSame('expired', $share->refresh()->status);
    }

    public function test_command_terjadwal_harian(): void
    {
        $this->assertArrayHasKey('location:purge-old', Artisan::all());

        $events = collect(app(Schedule::class)->events())->filter(fn ($e) => str_contains((string) $e->command, 'location:purge-old'));
        $this->assertCount(1, $events);
        $this->assertSame('15 3 * * *', $events->first()->expression);
    }

    public function test_anonimisasi_akun_menghapus_semua_data_lokasi_dan_mencabut_kebijakan_berbagi(): void
    {
        ['household' => $h, 'owner' => $owner, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live', 'emergency']);
        $this->consent($budi, $ani, $h->id, ['live']);
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point()]);
        $this->web($ani)->post('/location/sos', ['latitude' => -6.2, 'longitude' => 106.8]);
        LocationSetting::query()->create(['user_id' => $ani->id, 'retention_days' => 5]);
        $policyIds = LocationPermission::query()->pluck('sharing_policy_id');

        app(AccountLifecycle::class)->anonymize($ani->refresh());

        $this->assertSame(0, LocationRecord::query()->where('user_id', $ani->id)->count());
        $this->assertSame(0, LocationShare::query()->where('user_id', $ani->id)->count());
        $this->assertSame(0, EmergencyIncident::query()->where('user_id', $ani->id)->count());
        $this->assertSame(0, LocationSetting::query()->where('user_id', $ani->id)->count());
        $this->assertSame(0, LocationPermission::query()->count());
        $this->assertSame(0, DB::table('data_sharing_policies')->whereIn('id', $policyIds)->whereNull('revoked_at')->count());
    }

    public function test_ekspor_data_pribadi_mencakup_lokasi_terdekripsi_milik_sendiri(): void
    {
        ['household' => $h, 'ani' => $ani, 'budi' => $budi] = $this->family();
        $this->consent($ani, $budi, $h->id, ['live']);
        $this->share($ani, $h->id, history: true);
        $this->ingest($ani, $h->id, [$this->point(-6.2088, 106.8456)]);

        $export = app(AccountLifecycle::class)->export($ani);

        $this->assertArrayHasKey('location', $export);
        $this->assertSame('-6.2088000', $export['location']['records'][0]['latitude']);
        $this->assertCount(1, $export['location']['permissions_granted_by_me']);
        $this->assertSame([], app(LocationDataExporter::class)->export($budi->id)['records']);
        $this->assertContains(LocationDataExporter::class, array_map('get_class', iterator_to_array(app()->tagged(PersonalDataExporter::TAG))));
    }
}
