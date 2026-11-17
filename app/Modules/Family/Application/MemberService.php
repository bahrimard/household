<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Events\MemberJoined;
use App\Modules\Family\Events\MemberRemoved;
use App\Modules\Family\Models\HouseholdMember;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

final class MemberService
{
    public const ASSIGNABLE_ROLES = ['owner', 'admin', 'member', 'child', 'external'];

    public function __construct(
        private readonly Auditor $auditor,
        private readonly HouseholdService $households,
    ) {}

    public function add(string $householdId, string $personId, string $roleKey, ?string $actorUserId): HouseholdMember
    {
        $this->assertRole($roleKey);

        return DB::transaction(function () use ($householdId, $personId, $roleKey, $actorUserId) {
            if (HouseholdMember::query()->where('household_id', $householdId)->where('person_id', $personId)->where('status', 'active')->exists()) {
                throw new DomainRuleViolation('Orang ini sudah menjadi anggota rumah tangga.');
            }

            $member = HouseholdMember::query()->create([
                'household_id' => $householdId,
                'person_id' => $personId,
                'role_id' => $this->households->roleId($roleKey),
                'added_by_user_id' => $actorUserId,
            ]);
            $this->auditor->record('member.added', $householdId, 'person', $personId, ['role' => $roleKey], $actorUserId);
            event(new MemberJoined($householdId, $personId, $roleKey));

            return $member;
        });
    }

    /**
     * @param  string  $actorRoleKey  peran aktor di rumah tangga ini (hanya owner yang boleh memberi/mencabut owner)
     * @return bool false bila peran sudah sama (tidak ada yang ditulis, tidak ada jejak audit)
     */
    public function changeRole(string $householdId, string $memberId, string $roleKey, string $actorUserId, string $actorRoleKey): bool
    {
        $this->assertRole($roleKey);

        return DB::transaction(function () use ($householdId, $memberId, $roleKey, $actorUserId, $actorRoleKey): bool {
            $member = $this->lockedActiveMember($householdId, $memberId);
            $currentKey = $this->roleKey($member);

            if (($roleKey === 'owner' || $currentKey === 'owner') && $actorRoleKey !== 'owner') {
                throw new DomainRuleViolation('Hanya pemilik rumah tangga yang boleh mengubah peran pemilik.');
            }
            if ($currentKey === 'owner' && $roleKey !== 'owner' && $this->ownerCount($householdId) <= 1) {
                throw new DomainRuleViolation('Rumah tangga harus memiliki sedikitnya satu pemilik. Tunjuk pemilik lain terlebih dahulu.');
            }

            if ($currentKey === $roleKey) {
                return false;
            }

            $member->forceFill(['role_id' => $this->households->roleId($roleKey)])->save();
            $this->auditor->record('member.role_changed', $householdId, 'person', $member->person_id, ['from' => $currentKey, 'to' => $roleKey], $actorUserId);

            return true;
        });
    }

    /** Mengeluarkan anggota (atau keluar sendiri). Identitas person & relasi tetap ada; hanya akses rumah tangga yang dicabut. */
    public function remove(string $householdId, string $memberId, string $actorUserId, string $actorRoleKey, bool $self = false): void
    {
        DB::transaction(function () use ($householdId, $memberId, $actorUserId, $actorRoleKey, $self) {
            $member = $this->lockedActiveMember($householdId, $memberId);
            $currentKey = $this->roleKey($member);

            if ($currentKey === 'owner') {
                if ($actorRoleKey !== 'owner') {
                    throw new DomainRuleViolation('Hanya pemilik yang boleh mengeluarkan pemilik lain.');
                }
                if ($this->ownerCount($householdId) <= 1) {
                    throw new DomainRuleViolation('Pemilik terakhir tidak dapat keluar. Tunjuk pemilik lain atau arsipkan rumah tangga.');
                }
            }

            $member->forceFill(['status' => $self ? 'left' : 'removed', 'left_at' => now()])->save();
            $userId = DB::table('person_user_links')->where('person_id', $member->person_id)->value('user_id');
            $this->auditor->record($self ? 'member.left' : 'member.removed', $householdId, 'person', $member->person_id, ['role' => $currentKey], $actorUserId);
            event(new MemberRemoved($householdId, $member->person_id, $userId === null ? null : (string) $userId));
        });
    }

    private function lockedActiveMember(string $householdId, string $memberId): HouseholdMember
    {
        // Kunci semua anggota rumah tangga agar penghitungan pemilik tidak balapan.
        DB::table('household_members')->where('household_id', $householdId)->where('status', 'active')->lockForUpdate()->get('id');

        $member = HouseholdMember::query()->where('household_id', $householdId)->where('status', 'active')->find($memberId);
        if ($member === null) {
            throw new DomainRuleViolation('Anggota tidak ditemukan.');
        }

        return $member;
    }

    private function roleKey(HouseholdMember $member): string
    {
        return (string) DB::table('roles')->where('id', $member->role_id)->value('key');
    }

    private function ownerCount(string $householdId): int
    {
        return DB::table('household_members as hm')->join('roles as r', 'r.id', '=', 'hm.role_id')
            ->where('hm.household_id', $householdId)->where('hm.status', 'active')->where('r.key', 'owner')->count();
    }

    private function assertRole(string $roleKey): void
    {
        if (! in_array($roleKey, self::ASSIGNABLE_ROLES, true)) {
            throw new DomainRuleViolation('Peran tidak valid.', 'role');
        }
    }
}
