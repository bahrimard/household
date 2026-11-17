<?php

declare(strict_types=1);

namespace App\Modules\Access\Infrastructure;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class DbSharingPolicies implements SharingPolicies
{
    public function __construct(private readonly Auditor $auditor) {}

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
    ): string {
        $id = (string) Str::uuid7();
        DB::table('data_sharing_policies')->insert([
            'id' => $id,
            'resource_type' => $resourceType,
            'resource_id' => $resourceId,
            'grantee_type' => $granteeType,
            'grantee_id' => $granteeId,
            'permission' => $permission,
            'owner_person_id' => $ownerPersonId,
            'household_id' => $householdId,
            'granted_by_user_id' => $grantedByUserId,
            'expires_at' => $expiresAt,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->auditor->record('sharing.granted', $householdId, $resourceType, $resourceId, [
            'grantee_type' => $granteeType, 'grantee_id' => $granteeId, 'permission' => $permission,
            'expires_at' => $expiresAt?->toIso8601String(),
        ], $grantedByUserId);

        return $id;
    }

    public function revoke(string $policyId, ?string $byUserId = null): void
    {
        $policy = DB::table('data_sharing_policies')->where('id', $policyId)->first();
        if ($policy === null || $policy->revoked_at !== null) {
            return;
        }

        DB::table('data_sharing_policies')->where('id', $policyId)->update([
            'revoked_at' => now(), 'revoked_by_user_id' => $byUserId, 'updated_at' => now(),
        ]);

        $this->auditor->record('sharing.revoked', $policy->household_id, $policy->resource_type, $policy->resource_id, [
            'policy_id' => $policyId,
        ], $byUserId);
    }

    public function activeFor(string $resourceType, string $resourceId): array
    {
        return DB::table('data_sharing_policies')
            ->where('resource_type', $resourceType)->where('resource_id', $resourceId)
            ->where('grantee_type', 'user')
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderBy('created_at')
            ->get(['id', 'grantee_id', 'permission', 'expires_at', 'created_at'])->all();
    }

    public function resourceIdsSharedWithUser(string $resourceType, string $userId): array
    {
        return DB::table('data_sharing_policies')
            ->where('resource_type', $resourceType)
            ->where('grantee_type', 'user')->where('grantee_id', $userId)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->pluck('resource_id')->map(fn ($v) => (string) $v)->unique()->values()->all();
    }

    public function revokeAllFor(string $resourceType, string $resourceId): void
    {
        DB::table('data_sharing_policies')
            ->where('resource_type', $resourceType)->where('resource_id', $resourceId)->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }
}
