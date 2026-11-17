<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

/** Pencarian keanggotaan aktif. Selalu membaca kondisi terkini sehingga pencabutan keanggotaan langsung berlaku. */
interface MembershipLookup
{
    /** Kunci peran (owner/admin/member/child/external) bila user anggota aktif rumah tangga, selain itu null. */
    public function roleKeyFor(string $userId, string $householdId): ?string;

    public function personIdForUser(string $userId): ?string;

    /** @return list<string> */
    public function activeHouseholdIdsForUser(string $userId): array;

    public function isActiveMemberPerson(string $personId, string $householdId): bool;
}
