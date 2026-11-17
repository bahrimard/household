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

    /**
     * Berbagi aktif (belum dicabut/kedaluwarsa) atas sebuah resource kepada pengguna, untuk ditampilkan ke pemilik.
     *
     * @return list<object{id: string, grantee_id: string, permission: string, expires_at: ?string, created_at: string}>
     */
    public function activeFor(string $resourceType, string $resourceId): array;

    /** @return list<string> id resource bertipe tertentu yang kini dibagikan langsung kepada user */
    public function resourceIdsSharedWithUser(string $resourceType, string $userId): array;
}
