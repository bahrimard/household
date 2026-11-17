<?php

declare(strict_types=1);

namespace App\Modules\Planning\Application;

use App\Modules\Family\Events\HouseholdCreated;
use App\Modules\Planning\Models\Calendar;

/** Menyiapkan kalender bawaan: satu kalender keluarga per rumah tangga, satu kalender pribadi per pengguna. */
final class CalendarProvisioner
{
    public function onHouseholdCreated(HouseholdCreated $event): void
    {
        $this->household($event->householdId);
    }

    public function household(string $householdId): Calendar
    {
        return Calendar::query()->where('household_id', $householdId)->whereNull('owner_user_id')->where('is_default', true)->first()
            ?? Calendar::query()->create([
                'household_id' => $householdId, 'owner_user_id' => null, 'name' => 'Keluarga',
                'color' => '#0f766e', 'visibility' => 'household', 'is_default' => true,
            ]);
    }

    public function personal(string $userId, string $householdId): Calendar
    {
        return Calendar::query()->where('household_id', $householdId)->where('owner_user_id', $userId)->where('is_default', true)->first()
            ?? Calendar::query()->create([
                'household_id' => $householdId, 'owner_user_id' => $userId, 'name' => 'Pribadi',
                'color' => '#7c3aed', 'visibility' => 'private', 'is_default' => true,
            ]);
    }
}
