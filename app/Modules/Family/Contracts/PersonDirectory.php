<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

use App\Modules\Family\Data\PersonView;

interface PersonDirectory
{
    public function findPerson(string $personId): ?PersonView;

    /** @param  list<string>  $personIds
     * @return array<string, PersonView> */
    public function findMany(array $personIds): array;

    /** @return list<PersonView> anggota aktif rumah tangga */
    public function membersOf(string $householdId): array;

    /** @return list<string> user id dari anggota aktif yang punya akun */
    public function memberUserIds(string $householdId): array;

    public function userIdForPerson(string $personId): ?string;

    public function personIdForUser(string $userId): ?string;
}
