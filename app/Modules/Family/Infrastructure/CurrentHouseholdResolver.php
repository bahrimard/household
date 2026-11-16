<?php

declare(strict_types=1);

namespace App\Modules\Family\Infrastructure;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Data\HouseholdView;

/**
 * Rumah tangga aktif: header `X-Household-Id` (API/offline sync) atau sesi (web), selalu divalidasi
 * terhadap keanggotaan aktif pada saat dibaca. Header yang tidak valid TIDAK jatuh ke default (menghindari salah-konteks).
 */
final class CurrentHouseholdResolver implements CurrentHousehold
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly HouseholdDirectory $households,
    ) {}

    public function id(): ?string
    {
        $userId = request()->user()?->getAuthIdentifier();
        if ($userId === null) {
            return null;
        }
        $userId = (string) $userId;

        $header = (string) request()->header('X-Household-Id', '');
        if ($header !== '') {
            return $this->memberships->roleKeyFor($userId, $header) !== null ? $header : null;
        }

        $sessionId = request()->hasSession() ? (string) request()->session()->get('household_id', '') : '';
        if ($sessionId !== '' && $this->memberships->roleKeyFor($userId, $sessionId) !== null) {
            return $sessionId;
        }

        return $this->memberships->activeHouseholdIdsForUser($userId)[0] ?? null;
    }

    public function requireId(): string
    {
        return $this->id() ?? abort(409, 'Pilih atau buat rumah tangga terlebih dahulu.');
    }

    public function view(): ?HouseholdView
    {
        $id = $this->id();

        return $id === null ? null : $this->households->findHousehold($id);
    }

    public function switchTo(string $householdId): void
    {
        $userId = (string) request()->user()?->getAuthIdentifier();
        abort_unless($this->memberships->roleKeyFor($userId, $householdId) !== null, 403);
        request()->session()->put('household_id', $householdId);
    }
}
