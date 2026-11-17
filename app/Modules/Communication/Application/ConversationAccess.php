<?php

declare(strict_types=1);

namespace App\Modules\Communication\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Communication\Models\Conversation;
use App\Modules\Communication\Models\ConversationMember;
use App\Modules\Family\Contracts\MembershipLookup;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Satu-satunya pintu akses percakapan (baca, kirim, ubah). Deny by default; dievaluasi ulang pada SETIAP
 * pemanggilan sehingga pengeluaran dari rumah tangga atau perubahan kebijakan anak langsung berlaku:
 *  1. Anggota percakapan aktif (keanggotaan eksplisit).
 *  2. Authorizer: anggota rumah tangga aktif + izin chat.use.
 *  3. Direct: kedua pihak masih anggota aktif rumah tangga percakapan.
 *  4. Anak: kebijakan wali (allowed/restricted/disabled).
 */
final class ConversationAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
        private readonly ChildPolicyService $childPolicies,
    ) {}

    public function allows(string $userId, Conversation $conversation): bool
    {
        $householdId = $conversation->household_id;
        if ($householdId === null) {
            return false;
        }

        $memberUserIds = $this->activeMemberUserIds($conversation->id);
        if (! in_array($userId, $memberUserIds, true)) {
            return false;
        }

        if (! $this->authorizer->allows($userId, 'chat.use', ResourceContext::household($householdId))) {
            return false;
        }

        if ($conversation->type === 'direct') {
            // Semua pihak (termasuk yang keanggotaan percakapannya sudah ditutup) harus masih anggota rumah tangga.
            $both = ConversationMember::query()->where('conversation_id', $conversation->id)->pluck('user_id')->map(fn ($v) => (string) $v)->unique()->all();
            foreach ($both as $uid) {
                if ($this->memberships->roleKeyFor($uid, $householdId) === null) {
                    return false;
                }
            }
        }

        if ($this->memberships->roleKeyFor($userId, $householdId) === 'child') {
            $personId = $this->memberships->personIdForUser($userId);
            if ($personId === null) {
                return false;
            }
            $policy = $this->childPolicies->policyFor($householdId, $personId);

            return $policy->permits($this->childPolicies->involvesGuardian($householdId, $personId, array_values(array_diff($memberUserIds, [$userId]))));
        }

        return true;
    }

    /** @throws AuthorizationException */
    public function assert(string $userId, Conversation $conversation): void
    {
        if (! $this->allows($userId, $conversation)) {
            throw new AuthorizationException('Anda tidak memiliki akses ke percakapan ini.');
        }
    }

    /** @return list<string> */
    public function activeMemberUserIds(string $conversationId): array
    {
        return ConversationMember::query()->where('conversation_id', $conversationId)->whereNull('left_at')
            ->pluck('user_id')->map(fn ($v) => (string) $v)->all();
    }
}
