<?php

declare(strict_types=1);

namespace App\Modules\Access\Contracts;

use Carbon\CarbonInterface;

/** Berbagi resource secara eksplisit & sementara (PRD §4.3), termasuk lintas rumah tangga. */
interface SharingPolicies
{
    /**
     * @param  'user'|'person'|'household'  $granteeType
     * @param  'view'|'edit'  $permission
     * @return string id kebijakan
     */
    public function share(
        string $resourceType,
        string $resourceId,
        string $granteeType,
        string $granteeId,
        string $permission,
        ?string $ownerPersonId,
        ?string $householdId,
        string $grantedByUserId,
        ?CarbonInterface $expiresAt = null,
    ): string;

    public function revoke(string $policyId, ?string $byUserId = null): void;

    /** Cabut semua berbagi atas satu resource. */
    public function revokeAllFor(string $resourceType, string $resourceId): void;
}
