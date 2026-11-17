<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Location\Domain\SharePrecision;
use App\Modules\Location\Models\LocationShare;
use Illuminate\Support\Facades\DB;

/**
 * Sesi berbagi lokasi. Rekaman hanya diterima selama sesi aktif, sehingga tidak ada pelacakan diam-diam:
 * pemilik lokasi selalu melihat statusnya dan dapat menghentikannya kapan saja.
 */
final class SharingService
{
    public function __construct(private readonly Auditor $auditor) {}

    public function start(string $userId, string $householdId, SharePrecision $precision, ?int $durationMinutes, bool $saveHistory, ?string $deviceId = null): LocationShare
    {
        return DB::transaction(function () use ($userId, $householdId, $precision, $durationMinutes, $saveHistory, $deviceId) {
            // Satu sesi aktif per pengguna: sesi lama (di rumah tangga mana pun) diakhiri.
            LocationShare::query()->where('user_id', $userId)->where('status', 'active')
                ->update(['status' => 'stopped', 'stopped_at' => now(), 'updated_at' => now()]);

            $share = LocationShare::query()->create([
                'household_id' => $householdId,
                'user_id' => $userId,
                'precision_mode' => $precision->value,
                'status' => 'active',
                'save_history' => $saveHistory,
                'device_id' => $deviceId,
                'started_at' => now(),
                'expires_at' => $durationMinutes === null ? null : now()->addMinutes($durationMinutes),
            ]);

            $this->auditor->record('location.share_started', $householdId, 'location_share', $share->id, [
                'precision' => $precision->value, 'duration_minutes' => $durationMinutes, 'save_history' => $saveHistory,
            ], $userId);

            return $share;
        });
    }

    public function stop(string $userId, ?string $householdId = null): bool
    {
        /** @var LocationShare|null $share */
        $share = LocationShare::query()->where('user_id', $userId)->where('status', 'active')
            ->when($householdId !== null, fn ($q) => $q->where('household_id', $householdId))->first();
        if ($share === null) {
            return false;
        }

        $share->forceFill(['status' => 'stopped', 'stopped_at' => now()])->save();
        $this->auditor->record('location.share_stopped', $share->household_id, 'location_share', $share->id, [], $userId);

        return true;
    }

    /** Sesi yang benar-benar masih berlangsung (kedaluwarsa ditandai saat dibaca). */
    public function current(string $userId, string $householdId): ?LocationShare
    {
        /** @var LocationShare|null $share */
        $share = LocationShare::query()->where('user_id', $userId)->where('household_id', $householdId)->where('status', 'active')->first();
        if ($share === null) {
            return null;
        }
        if (! $share->isLive()) {
            $share->forceFill(['status' => 'expired', 'stopped_at' => $share->expires_at])->save();

            return null;
        }

        return $share;
    }
}
