<?php

declare(strict_types=1);

namespace App\Modules\Family\Infrastructure;

use App\Modules\Family\Application\InvitationService;
use App\Modules\Family\Contracts\InvitationGateway;
use App\Modules\Family\Data\InvitationPreview;
use App\Modules\Family\Models\Household;
use App\Modules\Family\Models\Person;
use App\Modules\Family\Models\RelationshipType;

final class FamilyInvitationGateway implements InvitationGateway
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function preview(string $token): ?InvitationPreview
    {
        $invitation = $this->invitations->findByToken($token);
        if ($invitation === null) {
            return null;
        }

        $label = null;
        if ($invitation->relationship_type_id !== null && $invitation->relationship_person_id !== null) {
            $type = RelationshipType::query()->find($invitation->relationship_type_id);
            $other = Person::query()->find($invitation->relationship_person_id);
            if ($type !== null && $other !== null) {
                $role = $invitation->relationship_as === 'from' ? $type->label : $type->inverse_label;
                $label = "Anda diusulkan sebagai {$role} dari {$other->full_name}";
            }
        }

        return new InvitationPreview(
            $invitation->email,
            (string) Household::query()->whereKey($invitation->household_id)->value('name'),
            (string) $invitation->status,
            $label,
        );
    }

    public function accept(string $token, string $userId, string $userEmail, bool $confirmRelationship): array
    {
        $invitation = $this->invitations->accept($token, $userId, $userEmail, $confirmRelationship);

        return ['status' => (string) $invitation->status, 'household_id' => (string) $invitation->household_id];
    }
}
