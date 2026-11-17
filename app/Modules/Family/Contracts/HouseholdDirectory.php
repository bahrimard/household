<?php

declare(strict_types=1);

namespace App\Modules\Family\Contracts;

use App\Modules\Family\Data\HouseholdView;

interface HouseholdDirectory
{
    public function findHousehold(string $householdId): ?HouseholdView;

    /** @return list<HouseholdView> rumah tangga tempat user menjadi anggota aktif */
    public function forUser(string $userId): array;
}
