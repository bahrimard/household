<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Shared\Support\DashboardWidget;

/** Widget dasbor untuk pemilik: permintaan akses darurat yang menunggu keputusan. Tanpa alasan/isi. */
final class PendingEmergencyWidget implements DashboardWidget
{
    public function __construct(private readonly MembershipLookup $memberships) {}

    public function order(): int
    {
        return 55;
    }

    public function render(string $householdId, string $userId): ?string
    {
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId === null) {
            return null;
        }
        $count = EmergencyAccessRequest::query()->where('owner_person_id', $personId)->where('status', Rules::PENDING)->count();
        if ($count === 0) {
            return null;
        }

        return view('legacy::widgets.pending', ['count' => $count])->render();
    }
}
