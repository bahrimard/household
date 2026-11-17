<?php

declare(strict_types=1);

namespace App\Modules\Media\Contracts;

use App\Modules\Media\Data\ActivityView;

/** Kontrak baca aktivitas untuk modul lain (mis. Accounting menautkan pengeluaran ke aktivitas). Hanya aktivitas yang terlihat oleh pengguna. */
interface ActivityDirectory
{
    /** @return list<ActivityView> */
    public function forHousehold(string $userId, string $householdId): array;

    public function find(string $userId, string $householdId, string $activityId): ?ActivityView;
}
