<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Communication\Domain\ChildChatPolicy;
use App\Modules\Communication\Models\ChildPolicy;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/** Kebijakan obrolan per anak (allowed | restricted | disabled), ditetapkan oleh wali anak atau pemilik rumah tangga. */
final class ChildPolicyService
{
    public function __construct(
        private readonly GuardianDirectory $guardians,
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly Auditor $auditor,
    ) {}

    public function policyFor(string $householdId, string $childPersonId): ChildChatPolicy
    {
        $value = ChildPolicy::query()->where('household_id', $householdId)->where('child_person_id', $childPersonId)->value('policy');

        return $value === null ? ChildChatPolicy::default() : ChildChatPolicy::from((string) $value);
    }

    /** @return list<array{person_id: string, name: string, policy: ChildChatPolicy}> anak yang boleh diatur pengguna ini */
    public function manageableChildren(string $userId, string $householdId): array
    {
        $out = [];
        foreach ($this->people->membersOf($householdId) as $person) {
            $childUserId = $this->people->userIdForPerson($person->id);
            if ($childUserId === null || $this->memberships->roleKeyFor($childUserId, $householdId) !== 'child') {
                continue;
            }
            if ($this->canManage($userId, $householdId, $person->id)) {
                $out[] = ['person_id' => $person->id, 'name' => $person->fullName, 'policy' => $this->policyFor($householdId, $person->id)];
            }
        }

        return $out;
    }

    public function canManage(string $userId, string $householdId, string $childPersonId): bool
    {
        $role = $this->memberships->roleKeyFor($userId, $householdId);
        if ($role === null) {
            return false;
        }
        if ($role === 'owner') {
            return true;
        }
        $personId = $this->memberships->personIdForUser($userId);

        return $personId !== null && in_array($personId, $this->guardians->guardianPersonIds($childPersonId), true);
    }

    public function set(string $actorUserId, string $householdId, string $childPersonId, ChildChatPolicy $policy): void
    {
        if (! $this->canManage($actorUserId, $householdId, $childPersonId)) {
            throw new AuthorizationException('Hanya wali anak atau pemilik rumah tangga yang dapat mengatur obrolan anak.');
        }

        $childUserId = $this->people->userIdForPerson($childPersonId);
        if ($childUserId === null || $this->memberships->roleKeyFor($childUserId, $householdId) !== 'child') {
            throw new DomainRuleViolation('Orang ini bukan anak/tanggungan aktif pada rumah tangga ini.', 'child');
        }

        DB::transaction(function () use ($actorUserId, $householdId, $childPersonId, $policy) {
            $row = ChildPolicy::query()->where('household_id', $householdId)->where('child_person_id', $childPersonId)->first();
            $previous = $row?->policy;
            if ($row === null) {
                ChildPolicy::query()->create([
                    'household_id' => $householdId, 'child_person_id' => $childPersonId,
                    'policy' => $policy->value, 'set_by_user_id' => $actorUserId,
                ]);
            } else {
                $row->forceFill(['policy' => $policy->value, 'set_by_user_id' => $actorUserId])->save();
            }
            $this->auditor->record('chat.child_policy_changed', $householdId, 'person', $childPersonId, [
                'from' => $previous, 'to' => $policy->value,
            ], $actorUserId);
        });
    }

    /**
     * Apakah salah satu user dalam $participantUserIds adalah wali aktif anak ini di rumah tangga tsb.
     *
     * @param  list<string>  $participantUserIds
     */
    public function involvesGuardian(string $householdId, string $childPersonId, array $participantUserIds): bool
    {
        $guardianIds = $this->guardians->guardianPersonIds($childPersonId);
        if ($guardianIds === []) {
            return false;
        }
        foreach ($participantUserIds as $uid) {
            $personId = $this->memberships->personIdForUser($uid);
            if ($personId !== null && $personId !== $childPersonId && in_array($personId, $guardianIds, true)
                && $this->memberships->isActiveMemberPerson($personId, $householdId)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Apakah kumpulan peserta ini boleh berbincang menurut kebijakan semua anak di dalamnya?
     *
     * @param  list<string>  $participantUserIds
     */
    public function participantsAllowed(string $householdId, array $participantUserIds): bool
    {
        foreach ($participantUserIds as $uid) {
            if ($this->memberships->roleKeyFor($uid, $householdId) !== 'child') {
                continue;
            }
            $personId = $this->memberships->personIdForUser($uid);
            if ($personId === null) {
                return false;
            }
            $others = array_values(array_diff($participantUserIds, [$uid]));
            if (! $this->policyFor($householdId, $personId)->permits($this->involvesGuardian($householdId, $personId, $others))) {
                return false;
            }
        }

        return true;
    }
}
