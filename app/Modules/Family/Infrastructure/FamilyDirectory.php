<?php

declare(strict_types=1);

namespace App\Modules\Family\Infrastructure;

use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Family\Data\HouseholdView;
use App\Modules\Family\Data\PersonView;
use Illuminate\Support\Facades\DB;

/** Implementasi kontrak baca modul Family. Tidak ada memo lintas pemanggilan: pencabutan keanggotaan langsung berlaku. */
final class FamilyDirectory implements HouseholdDirectory, MembershipLookup, PersonDirectory
{
    // ---- MembershipLookup ----

    public function roleKeyFor(string $userId, string $householdId): ?string
    {
        $key = DB::table('household_members as hm')
            ->join('person_user_links as pul', 'pul.person_id', '=', 'hm.person_id')
            ->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->join('households as h', 'h.id', '=', 'hm.household_id')
            ->where('pul.user_id', $userId)
            ->where('hm.household_id', $householdId)
            ->where('hm.status', 'active')
            ->whereNull('h.deleted_at')
            ->where('h.status', 'active')
            ->value('r.key');

        return $key === null ? null : (string) $key;
    }

    public function personIdForUser(string $userId): ?string
    {
        $id = DB::table('person_user_links')->where('user_id', $userId)->value('person_id');

        return $id === null ? null : (string) $id;
    }

    public function activeHouseholdIdsForUser(string $userId): array
    {
        return DB::table('household_members as hm')
            ->join('person_user_links as pul', 'pul.person_id', '=', 'hm.person_id')
            ->join('households as h', 'h.id', '=', 'hm.household_id')
            ->where('pul.user_id', $userId)
            ->where('hm.status', 'active')
            ->whereNull('h.deleted_at')
            ->where('h.status', 'active')
            ->pluck('hm.household_id')
            ->map(fn ($v) => (string) $v)
            ->all();
    }

    public function isActiveMemberPerson(string $personId, string $householdId): bool
    {
        return DB::table('household_members')
            ->where('person_id', $personId)->where('household_id', $householdId)->where('status', 'active')
            ->exists();
    }

    // ---- HouseholdDirectory ----

    public function findHousehold(string $householdId): ?HouseholdView
    {
        $row = DB::table('households')->where('id', $householdId)->whereNull('deleted_at')->first();

        return $row === null ? null : $this->householdView($row);
    }

    public function forUser(string $userId): array
    {
        $ids = $this->activeHouseholdIdsForUser($userId);
        if ($ids === []) {
            return [];
        }

        return DB::table('households')->whereIn('id', $ids)->orderBy('name')->get()
            ->map(fn ($row) => $this->householdView($row))->all();
    }

    // ---- PersonDirectory ----

    public function findPerson(string $personId): ?PersonView
    {
        $rows = $this->findMany([$personId]);

        return $rows[$personId] ?? null;
    }

    public function findMany(array $personIds): array
    {
        if ($personIds === []) {
            return [];
        }

        $rows = DB::table('persons as p')
            ->leftJoin('person_user_links as pul', 'pul.person_id', '=', 'p.id')
            ->whereIn('p.id', $personIds)->whereNull('p.deleted_at')
            ->get(['p.id', 'p.full_name', 'p.birth_date', 'p.is_deceased', 'pul.user_id']);

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->id] = new PersonView((string) $r->id, (string) $r->full_name, $r->user_id ? (string) $r->user_id : null, $r->birth_date, (bool) $r->is_deceased);
        }

        return $out;
    }

    public function membersOf(string $householdId): array
    {
        $ids = DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->pluck('person_id')->map(fn ($v) => (string) $v)->all();

        return array_values($this->findMany($ids));
    }

    public function memberUserIds(string $householdId): array
    {
        return DB::table('household_members as hm')
            ->join('person_user_links as pul', 'pul.person_id', '=', 'hm.person_id')
            ->where('hm.household_id', $householdId)->where('hm.status', 'active')
            ->pluck('pul.user_id')->map(fn ($v) => (string) $v)->all();
    }

    public function userIdForPerson(string $personId): ?string
    {
        $id = DB::table('person_user_links')->where('person_id', $personId)->value('user_id');

        return $id === null ? null : (string) $id;
    }

    private function householdView(object $row): HouseholdView
    {
        return new HouseholdView((string) $row->id, (string) $row->name, (string) $row->base_currency, (string) $row->timezone, (string) $row->status);
    }
}
