<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Location\Domain\Coordinates;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use App\Modules\Location\Models\LocationShare;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Cache;

/** Lokasi terakhir anggota rumah tangga yang memberi izin `live` kepada penonton. */
final class FamilyLocations
{
    public function __construct(
        private readonly LocationAccess $access,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
    ) {}

    /**
     * Hanya anggota yang (1) memberi izin live aktif, (2) masih anggota rumah tangga, dan
     * (3) sedang berbagi, yang ditampilkan posisinya. Dibaca ulang dari DB pada setiap pemanggilan.
     *
     * @return list<LocationSnapshot>
     */
    public function forViewer(string $viewerUserId, string $householdId): array
    {
        if (! $this->access->isMember($viewerUserId, $householdId)) {
            throw new AuthorizationException('Anda bukan anggota rumah tangga ini.');
        }

        $subjectIds = LocationPermission::query()->active()
            ->where('household_id', $householdId)->where('viewer_user_id', $viewerUserId)->where('scope', LocationScope::Live->value)
            ->pluck('subject_user_id')->unique()->values()->all();

        $subjectIds = array_values(array_filter(
            array_map('strval', $subjectIds),
            fn (string $id) => $this->access->canView($viewerUserId, $id, $householdId, LocationScope::Live),
        ));
        if ($subjectIds === []) {
            return [];
        }

        $names = $this->users->findMany($subjectIds);
        $out = [];
        foreach ($subjectIds as $subjectId) {
            $out[] = $this->snapshot($subjectId, $householdId, $names[$subjectId]->name ?? 'Anggota');
        }
        usort($out, fn (LocationSnapshot $a, LocationSnapshot $b) => strcmp($a->name, $b->name));

        // Dicatat paling banyak sekali per 10 menit per penonton agar polling halaman tidak membanjiri jejak audit.
        if (Cache::add("location-view-audit:{$viewerUserId}:{$householdId}", 1, 600)) {
            $this->auditor->record('location.live_viewed', $householdId, 'location', null, ['subject_count' => count($out)], $viewerUserId);
        }

        return $out;
    }

    private function snapshot(string $subjectId, string $householdId, string $name): LocationSnapshot
    {
        /** @var LocationShare|null $share */
        $share = LocationShare::query()->where('user_id', $subjectId)->where('household_id', $householdId)->where('status', 'active')->first();
        if ($share === null || ! $share->isLive()) {
            return new LocationSnapshot($subjectId, $name, false);
        }

        /** @var LocationRecord|null $record */
        $record = LocationRecord::query()->where('user_id', $subjectId)->where('share_id', $share->id)->orderByDesc('recorded_at')->first();
        if ($record === null) {
            return new LocationSnapshot($subjectId, $name, true, shareExpiresAt: $share->expires_at);
        }

        return new LocationSnapshot(
            $subjectId, $name, true,
            Coordinates::of($record->latitude, $record->longitude),
            $record->accuracy_m, $record->battery_pct, $record->recorded_at,
            $share->precision_mode === 'approx', $share->expires_at,
        );
    }
}
