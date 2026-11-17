<?php

declare(strict_types=1);

namespace App\Modules\Family\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Mail\HouseholdInvitationMail;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\HouseholdInvitation;
use App\Modules\Family\Models\Relationship;
use App\Modules\Family\Models\RelationshipType;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Undangan anggota (PRD §5.6): email + tautan berkedaluwarsa, konfirmasi relasi oleh penerima,
 * persetujuan keanggotaan oleh pengelola (otomatis bila pengundang adalah pemilik), dan pencabutan.
 */
final class InvitationService
{
    public const TTL_DAYS = 7;

    public function __construct(
        private readonly Auditor $auditor,
        private readonly MemberService $members,
        private readonly RelationshipService $relationships,
        private readonly ApprovalNotifier $approvalNotifier,
    ) {}

    /**
     * @param  array{relationship_type_id?: ?string, relationship_person_id?: ?string, relationship_as?: ?string}  $relationship
     * @return array{0: HouseholdInvitation, 1: string} [undangan, token mentah]
     */
    public function invite(string $householdId, string $inviterUserId, string $inviterRoleKey, string $email, string $roleKey, array $relationship = []): array
    {
        if (! in_array($roleKey, MemberService::ASSIGNABLE_ROLES, true)) {
            throw new DomainRuleViolation('Peran tidak valid.', 'role_key');
        }
        if ($roleKey === 'owner' && $inviterRoleKey !== 'owner') {
            throw new DomainRuleViolation('Hanya pemilik yang boleh mengundang pemilik baru.', 'role_key');
        }
        $email = mb_strtolower(trim($email));

        $typeId = $relationship['relationship_type_id'] ?? null;
        $personId = $relationship['relationship_person_id'] ?? null;
        $as = $relationship['relationship_as'] ?? null;
        if ($typeId !== null && $typeId !== '') {
            if ($personId === null || ! in_array($as, ['from', 'to'], true) || ! RelationshipType::query()->whereKey($typeId)->exists()) {
                throw new DomainRuleViolation('Relasi yang diusulkan tidak lengkap.', 'relationship_type_id');
            }
        } else {
            $typeId = $personId = $as = null;
        }

        $token = Str::random(48);

        $invitation = DB::transaction(function () use ($householdId, $inviterUserId, $inviterRoleKey, $email, $roleKey, $typeId, $personId, $as, $token) {
            // Satu undangan aktif per email per rumah tangga: undangan lama dicabut.
            HouseholdInvitation::query()->where('household_id', $householdId)->where('email', $email)
                ->whereIn('status', ['pending', 'awaiting_approval'])->update(['status' => 'revoked', 'decided_at' => now(), 'decided_by_user_id' => $inviterUserId]);

            return HouseholdInvitation::query()->create([
                'household_id' => $householdId,
                'email' => $email,
                'role_key' => $roleKey,
                'relationship_type_id' => $typeId,
                'relationship_person_id' => $personId,
                'relationship_as' => $as,
                'token_hash' => hash('sha256', $token),
                'status' => 'pending',
                'expires_at' => now()->addDays(self::TTL_DAYS),
                'invited_by_user_id' => $inviterUserId,
                'auto_approve' => $inviterRoleKey === 'owner',
            ]);
        });

        $this->auditor->record('invitation.sent', $householdId, 'invitation', $invitation->id, ['role' => $roleKey, 'email_hash' => hash('sha256', $email)], $inviterUserId);

        $household = Household::query()->findOrFail($householdId);
        Mail::to($email)->send(new HouseholdInvitationMail($household->name, route('invitations.show', $token), $invitation->expires_at));

        return [$invitation, $token];
    }

    public function findByToken(string $token): ?HouseholdInvitation
    {
        $invitation = HouseholdInvitation::query()->where('token_hash', hash('sha256', $token))->first();
        if ($invitation !== null && $invitation->status === 'pending' && $invitation->isExpired()) {
            $invitation->forceFill(['status' => 'expired'])->save();
        }

        return $invitation;
    }

    /** Penerima menerima undangan. Mengembalikan undangan dengan status 'accepted' atau 'awaiting_approval'. */
    public function accept(string $token, string $userId, string $userEmail, bool $confirmRelationship): HouseholdInvitation
    {
        return DB::transaction(function () use ($token, $userId, $userEmail, $confirmRelationship) {
            $invitation = HouseholdInvitation::query()->where('token_hash', hash('sha256', $token))->lockForUpdate()->first();
            if ($invitation === null) {
                throw new DomainRuleViolation('Undangan tidak ditemukan.');
            }
            if ($invitation->status !== 'pending') {
                throw new DomainRuleViolation('Undangan ini sudah tidak berlaku.');
            }
            if ($invitation->isExpired()) {
                $invitation->forceFill(['status' => 'expired'])->save();
                throw new DomainRuleViolation('Undangan sudah kedaluwarsa. Minta undangan baru.');
            }
            if (mb_strtolower(trim($userEmail)) !== $invitation->email) {
                throw new DomainRuleViolation('Undangan ini ditujukan untuk email lain. Masuk dengan akun yang sesuai.');
            }

            $invitation->forceFill([
                'accepted_by_user_id' => $userId,
                'accepted_at' => now(),
                'relationship_confirmed' => $confirmRelationship,
                'status' => 'awaiting_approval',
            ])->save();
            $this->auditor->record('invitation.accepted', $invitation->household_id, 'invitation', $invitation->id, [], $userId);

            if ($invitation->auto_approve) {
                $this->activate($invitation, $invitation->invited_by_user_id);
            } else {
                $this->approvalNotifier->awaitingApproval($invitation, $userId);
            }

            return $invitation->refresh();
        });
    }

    /** Pengelola menyetujui keanggotaan. */
    public function approve(string $householdId, string $invitationId, string $actorUserId): HouseholdInvitation
    {
        return DB::transaction(function () use ($householdId, $invitationId, $actorUserId) {
            $invitation = HouseholdInvitation::query()->where('household_id', $householdId)->lockForUpdate()->find($invitationId);
            if ($invitation === null || $invitation->status !== 'awaiting_approval') {
                throw new DomainRuleViolation('Tidak ada undangan yang menunggu persetujuan.');
            }
            $this->activate($invitation, $actorUserId);

            return $invitation->refresh();
        });
    }

    public function reject(string $householdId, string $invitationId, string $actorUserId): void
    {
        $this->close($householdId, $invitationId, $actorUserId, ['awaiting_approval'], 'rejected', 'invitation.rejected');
    }

    public function revoke(string $householdId, string $invitationId, string $actorUserId): void
    {
        $this->close($householdId, $invitationId, $actorUserId, ['pending', 'awaiting_approval'], 'revoked', 'invitation.revoked');
    }

    private function close(string $householdId, string $invitationId, string $actorUserId, array $from, string $to, string $action): void
    {
        $invitation = HouseholdInvitation::query()->where('household_id', $householdId)->find($invitationId);
        if ($invitation === null || ! in_array($invitation->status, $from, true)) {
            throw new DomainRuleViolation('Undangan tidak dapat diubah.');
        }
        $invitation->forceFill(['status' => $to, 'decided_by_user_id' => $actorUserId, 'decided_at' => now()])->save();
        $this->auditor->record($action, $householdId, 'invitation', $invitation->id, [], $actorUserId);
    }

    private function activate(HouseholdInvitation $invitation, string $deciderUserId): void
    {
        $personId = DB::table('person_user_links')->where('user_id', $invitation->accepted_by_user_id)->value('person_id');
        if ($personId === null) {
            throw new DomainRuleViolation('Akun penerima belum memiliki identitas person.');
        }
        $personId = (string) $personId;

        if (! DB::table('household_members')->where('household_id', $invitation->household_id)->where('person_id', $personId)->where('status', 'active')->exists()) {
            $this->members->add($invitation->household_id, $personId, $invitation->role_key, $deciderUserId);
        }

        // Relasi yang diusulkan dibuat hanya bila penerima mengonfirmasinya.
        if ($invitation->relationship_confirmed && $invitation->relationship_type_id !== null && $invitation->relationship_person_id !== null) {
            [$from, $to] = $invitation->relationship_as === 'from'
                ? [$personId, $invitation->relationship_person_id]
                : [$invitation->relationship_person_id, $personId];

            $exists = Relationship::query()->where('relationship_type_id', $invitation->relationship_type_id)->where('status', 'active')
                ->where(fn ($q) => $q->where(fn ($w) => $w->where('from_person_id', $from)->where('to_person_id', $to))
                    ->orWhere(fn ($w) => $w->where('from_person_id', $to)->where('to_person_id', $from)))->exists();
            if (! $exists) {
                $this->relationships->create($invitation->invited_by_user_id, $from, $to, $invitation->relationship_type_id, [
                    'verification_status' => 'confirmed',
                ]);
            }
        }

        $invitation->forceFill(['status' => 'accepted', 'decided_by_user_id' => $deciderUserId, 'decided_at' => now()])->save();
        $this->auditor->record('invitation.approved', $invitation->household_id, 'invitation', $invitation->id, [], $deciderUserId);
    }
}
