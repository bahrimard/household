<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/** Riwayat lokasi: hanya pemilik atau penonton dengan izin cakupan `history` yang aktif. */
final class HistoryQuery
{
    public const MAX_ROWS = 500;

    public function __construct(private readonly LocationAccess $access, private readonly Auditor $auditor) {}

    /**
     * @return Collection<int, LocationRecord>
     *
     * @throws AuthorizationException
     */
    public function forSubject(string $viewerUserId, string $subjectUserId, string $householdId, ?CarbonInterface $from = null, ?CarbonInterface $to = null, int $limit = 200): Collection
    {
        $this->access->assertCanView($viewerUserId, $subjectUserId, $householdId, LocationScope::History);

        $records = LocationRecord::query()
            ->where('household_id', $householdId)->where('user_id', $subjectUserId)
            ->when($from !== null, fn ($q) => $q->where('recorded_at', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('recorded_at', '<=', $to))
            ->orderByDesc('recorded_at')
            ->limit(max(1, min($limit, self::MAX_ROWS)))
            ->get();

        if ($viewerUserId !== $subjectUserId) {
            $this->auditor->record('location.history_viewed', $householdId, 'location', null, [
                'subject_user_id' => $subjectUserId, 'points' => $records->count(),
            ], $viewerUserId);
        }

        return $records;
    }

    /**
     * Anggota yang riwayatnya boleh dilihat penonton (pemilik sendiri + pemberi izin history aktif).
     *
     * @return list<string> user id
     */
    public function subjectsFor(string $viewerUserId, string $householdId): array
    {
        $ids = LocationPermission::query()->active()
            ->where('household_id', $householdId)->where('viewer_user_id', $viewerUserId)->where('scope', LocationScope::History->value)
            ->pluck('subject_user_id')->unique()->map(fn ($v) => (string) $v)->all();

        $allowed = array_values(array_filter($ids, fn (string $id) => $this->access->canView($viewerUserId, $id, $householdId, LocationScope::History)));

        return [$viewerUserId, ...$allowed];
    }
}
