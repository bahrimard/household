<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Location\Models\LocationPermission;
use Illuminate\Support\Collection;

/** Data untuk halaman /location: persetujuan, penerima, anak yang dikelola, lokasi anggota, insiden. */
final class LocationOverview
{
    public function __construct(
        private readonly LocationAccess $access,
        private readonly PersonDirectory $people,
        private readonly UserDirectory $users,
        private readonly SharingService $sharing,
        private readonly FamilyLocations $family,
        private readonly EmergencyService $emergency,
        private readonly SettingsService $settings,
        private readonly HistoryQuery $history,
    ) {}

    /** @return array<string, mixed> */
    public function build(string $userId, string $householdId): array
    {
        $members = [];
        foreach ($this->people->membersOf($householdId) as $person) {
            if ($person->userId !== null) {
                $members[$person->userId] = $person->fullName;
            }
        }

        $children = $this->access->managedChildren($userId, $householdId);

        $granted = $this->permissionsFrom($userId, $householdId);
        $childGrants = [];
        foreach ($children as $childId) {
            $childGrants[$childId] = $this->permissionsFrom($childId, $householdId);
        }

        $received = LocationPermission::query()->active()
            ->where('household_id', $householdId)->where('viewer_user_id', $userId)
            ->orderBy('granted_at')->get();

        $names = $this->users->findMany(array_values(array_unique([
            ...$received->pluck('subject_user_id')->map(fn ($v) => (string) $v)->all(),
        ])));

        return [
            'userId' => $userId,
            'myRole' => $this->access->roleOf($userId, $householdId),
            'members' => $members,
            'candidates' => array_diff_key($members, [$userId => true]),
            'share' => $this->sharing->current($userId, $householdId),
            'granted' => $granted,
            'children' => array_intersect_key($members, array_flip($children)),
            'childGrants' => $childGrants,
            'received' => $received->groupBy('subject_user_id')->map(fn (Collection $rows, string $subjectId) => [
                'name' => $names[$subjectId]->name ?? ($members[$subjectId] ?? 'Anggota'),
                'scopes' => $rows->pluck('scope')->all(),
                'expires_at' => $rows->pluck('expires_at')->filter()->min(),
            ])->all(),
            'locations' => $this->family->forViewer($userId, $householdId),
            'incidents' => $this->emergency->visibleTo($userId, $householdId),
            'contacts' => $this->emergency->recipientNames($userId, $householdId),
            'retentionDays' => $this->settings->retentionDays($userId),
            'historySubjects' => $this->history->subjectsFor($userId, $householdId),
        ];
    }

    /**
     * Izin yang diberikan seseorang (belum dicabut; yang kedaluwarsa ditandai di tampilan).
     *
     * @return Collection<int, LocationPermission>
     */
    private function permissionsFrom(string $subjectUserId, string $householdId): Collection
    {
        return LocationPermission::query()->where('household_id', $householdId)->where('subject_user_id', $subjectUserId)
            ->whereNull('revoked_at')->orderBy('viewer_user_id')->orderBy('scope')->get();
    }
}
