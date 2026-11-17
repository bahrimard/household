<?php

declare(strict_types=1);

namespace App\Modules\Communication\Infrastructure;

use App\Modules\Access\Contracts\SharingPolicies;

/** Pembaca berbagi aktif lewat kontrak Access (SharingPolicies) agar pemilik dapat melihat dan mencabut berbagi. */
final class SharingLedger
{
    public function __construct(private readonly SharingPolicies $policies) {}

    /** @return list<object{id: string, grantee_id: string, permission: string, expires_at: ?string, created_at: string}> */
    public function activeFor(string $resourceType, string $resourceId): array
    {
        return $this->policies->activeFor($resourceType, $resourceId);
    }

    /** @return list<string> id resource yang kini dibagikan kepada user */
    public function resourceIdsSharedWithUser(string $resourceType, string $userId): array
    {
        return $this->policies->resourceIdsSharedWithUser($resourceType, $userId);
    }
}
