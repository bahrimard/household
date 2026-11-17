<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use Illuminate\Support\Facades\DB;

/**
 * Siapa boleh melihat/mengubah sebuah person (PRD §14.3: identitas satu, privasi tetap terjaga).
 *  - Detail: diri sendiri, pembuat, atau anggota rumah tangga yang sama.
 *  - Ubah: diri sendiri, pembuat, atau pengelola (family.manage) di rumah tangga bersama.
 *  - Kerabat jauh hanya terlihat nama dan relasinya (lihat FamilyTreeBuilder), bukan detail pribadi.
 */
final class FamilyAccess
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly Authorizer $authorizer,
    ) {}

    public function canViewDetails(string $userId, string $personId): bool
    {
        return $this->isSelfOrCreator($userId, $personId) || $this->sharedHouseholdIds($userId, $personId) !== [];
    }

    /** Boleh dilihat sebagai simpul pohon (nama saja) bila terhubung dengan salah satu person yang terlihat. */
    public function canView(string $userId, string $personId): bool
    {
        if ($this->canViewDetails($userId, $personId)) {
            return true;
        }

        return $this->isRelatedToVisible($userId, $personId);
    }

    public function canEdit(string $userId, string $personId): bool
    {
        if ($this->isSelfOrCreator($userId, $personId)) {
            return true;
        }

        foreach ($this->sharedHouseholdIds($userId, $personId) as $householdId) {
            if ($this->authorizer->allows($userId, 'family.manage', ResourceContext::household($householdId))) {
                return true;
            }
        }

        return false;
    }

    private function isSelfOrCreator(string $userId, string $personId): bool
    {
        if ($this->memberships->personIdForUser($userId) === $personId) {
            return true;
        }

        return DB::table('persons')->where('id', $personId)->where('created_by_user_id', $userId)->exists();
    }

    /** @return list<string> */
    private function sharedHouseholdIds(string $userId, string $personId): array
    {
        $mine = $this->memberships->activeHouseholdIdsForUser($userId);
        if ($mine === []) {
            return [];
        }

        return DB::table('household_members')->where('person_id', $personId)->where('status', 'active')
            ->whereIn('household_id', $mine)->pluck('household_id')->map(fn ($v) => (string) $v)->all();
    }

    private function isRelatedToVisible(string $userId, string $personId): bool
    {
        $myPerson = $this->memberships->personIdForUser($userId);
        $anchors = DB::table('household_members')->whereIn('household_id', $this->memberships->activeHouseholdIdsForUser($userId))
            ->where('status', 'active')->pluck('person_id')->map(fn ($v) => (string) $v)->all();
        if ($myPerson !== null) {
            $anchors[] = $myPerson;
        }
        $anchors = array_merge($anchors, DB::table('persons')->where('created_by_user_id', $userId)->pluck('id')->map(fn ($v) => (string) $v)->all());
        if ($anchors === []) {
            return false;
        }

        return DB::table('relationships')->where(function ($q) use ($personId, $anchors) {
            $q->where(fn ($w) => $w->where('from_person_id', $personId)->whereIn('to_person_id', $anchors))
                ->orWhere(fn ($w) => $w->where('to_person_id', $personId)->whereIn('from_person_id', $anchors));
        })->exists();
    }
}
