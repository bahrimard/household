<?php

declare(strict_types=1);

namespace App\Modules\Family\Infrastructure;

use App\Modules\Family\Contracts\GuardianLookup;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use Illuminate\Support\Facades\DB;

final class FamilyGuardianLookup implements GuardianLookup
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
    ) {}

    public function guardianPersonIds(string $childPersonId): array
    {
        return DB::table('relationships as r')
            ->join('relationship_types as t', 't.id', '=', 'r.relationship_type_id')
            ->where('r.to_person_id', $childPersonId)
            ->where('t.is_parental', true)
            ->where('r.status', 'active')
            ->where(fn ($q) => $q->whereNull('r.end_date')->orWhere('r.end_date', '>=', now()->toDateString()))
            ->pluck('r.from_person_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    public function isGuardianOf(string $guardianUserId, string $childUserId, string $householdId): bool
    {
        if ($guardianUserId === $childUserId) {
            return false;
        }
        if ($this->memberships->roleKeyFor($childUserId, $householdId) !== 'child') {
            return false;
        }
        if ($this->memberships->roleKeyFor($guardianUserId, $householdId) === null) {
            return false;
        }
        if ($this->users->managerOf($childUserId) === $guardianUserId) {
            return true;
        }

        $guardianPerson = $this->memberships->personIdForUser($guardianUserId);
        $childPerson = $this->memberships->personIdForUser($childUserId);
        if ($guardianPerson === null || $childPerson === null) {
            return false;
        }

        return in_array($guardianPerson, $this->guardianPersonIds($childPerson), true);
    }
}
