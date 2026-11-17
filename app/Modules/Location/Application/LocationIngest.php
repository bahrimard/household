<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Location\Domain\Coordinates;
use App\Modules\Location\Domain\SharePrecision;
use App\Modules\Location\Models\LocationRecord;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/** Penerimaan batch titik lokasi dari klien (web maupun API), hanya saat sesi berbagi aktif. */
final class LocationIngest
{
    /** Titik lebih tua dari ini dianggap basi (klien offline terlalu lama) dan dilewati. */
    public const MAX_AGE_DAYS = 7;

    public const MAX_BATCH = 100;

    private const TIME_FORMAT = 'Y-m-d H:i:s.u';

    public function __construct(private readonly SharingService $sharing) {}

    /**
     * @param  list<array<string, mixed>>  $points  kunci: latitude, longitude, accuracy, speed, battery, recorded_at
     * @return array{accepted: int, skipped: int}
     *
     * @throws DomainRuleViolation bila tidak ada sesi berbagi aktif
     */
    public function ingest(string $userId, string $householdId, array $points, ?string $deviceId = null): array
    {
        $share = $this->sharing->current($userId, $householdId)
            ?? throw new DomainRuleViolation('Tidak ada sesi berbagi lokasi yang aktif. Aktifkan berbagi lokasi terlebih dahulu.', 'share');

        if (count($points) > self::MAX_BATCH) {
            throw new DomainRuleViolation('Maksimal '.self::MAX_BATCH.' titik per permintaan.', 'records');
        }

        $precision = SharePrecision::from($share->precision_mode);
        $now = CarbonImmutable::now();
        $prepared = [];

        foreach ($points as $point) {
            $recordedAt = ! empty($point['recorded_at'])
                ? CarbonImmutable::parse((string) $point['recorded_at'])->utc()
                : $now;

            // Di luar jendela waktu yang wajar, sebelum sesi dimulai, atau setelah sesi berakhir: dilewati.
            if ($recordedAt->lt($now->subDays(self::MAX_AGE_DAYS)) || $recordedAt->gt($now->addMinutes(2))
                || $recordedAt->lt($share->started_at->subMinute()) || ($share->expires_at !== null && $recordedAt->gt($share->expires_at))) {
                continue;
            }

            $coordinates = $precision->apply(Coordinates::of($point['latitude'] ?? null, $point['longitude'] ?? null));
            $accuracy = isset($point['accuracy']) ? max(0.0, (float) $point['accuracy']) : null;
            if ($precision === SharePrecision::Approx) {
                $accuracy = max($accuracy ?? 0.0, 1000.0);
            }

            $prepared[$recordedAt->format(self::TIME_FORMAT)] = [
                'coordinates' => $coordinates,
                'recorded_at' => $recordedAt,
                'accuracy' => $accuracy === null ? null : min($accuracy, 9_999_999.0),
                'speed' => isset($point['speed']) ? max(0.0, min((float) $point['speed'], 9_999_999.0)) : null,
                'battery' => isset($point['battery']) ? max(0, min(100, (int) round((float) $point['battery']))) : null,
            ];
        }

        $accepted = 0;
        DB::transaction(function () use ($prepared, $share, $userId, $householdId, $deviceId, &$accepted) {
            // Pengiriman ulang batch yang sama tidak menggandakan data (idempoten per waktu rekam).
            $existing = $prepared === [] ? [] : LocationRecord::query()->where('user_id', $userId)
                ->whereIn('recorded_at', array_map(fn (array $p) => $p['recorded_at'], array_values($prepared)))
                ->get(['recorded_at'])->map(fn (LocationRecord $r) => $r->recorded_at->format(self::TIME_FORMAT))->all();

            foreach ($prepared as $key => $p) {
                if (in_array($key, $existing, true)) {
                    continue;
                }
                LocationRecord::query()->create([
                    'household_id' => $householdId,
                    'user_id' => $userId,
                    'share_id' => $share->id,
                    'device_id' => $deviceId,
                    'latitude' => $p['coordinates']->latitudeString(),
                    'longitude' => $p['coordinates']->longitudeString(),
                    'accuracy_m' => $p['accuracy'],
                    'speed_mps' => $p['speed'],
                    'battery_pct' => $p['battery'],
                    'recorded_at' => $p['recorded_at'],
                ]);
                $accepted++;
            }

            if (! $share->save_history && $accepted > 0) {
                // Riwayat tidak diaktifkan: hanya titik terbaru yang disimpan (untuk "lokasi terakhir").
                $latest = LocationRecord::query()->where('share_id', $share->id)->orderByDesc('recorded_at')->value('id');
                LocationRecord::query()->where('share_id', $share->id)->where('id', '<>', $latest)->delete();
            }
        });

        return ['accepted' => $accepted, 'skipped' => count($points) - $accepted];
    }
}
