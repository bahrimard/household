<?php

declare(strict_types=1);

namespace App\Modules\Access\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Evaluator otorisasi. Urutan keputusan:
 *  1. Akun aktif? Jika tidak → tolak.
 *  2. Tanpa konteks resource → izinkan (fitur tingkat akun, mis. membuat rumah tangga).
 *  3. Kebijakan berbagi eksplisit aktif (belum kedaluwarsa/dicabut) → izinkan sesuai tingkatnya.
 *  4. Resource pribadi (tanpa rumah tangga) → hanya pemilik.
 *  5. Resource rumah tangga → wajib anggota aktif; klasifikasi Private/HighlySensitive hanya untuk pemilik
 *     (peran owner/admin TIDAK otomatis boleh); selain itu peran harus memiliki izin tersebut.
 * Keanggotaan dibaca ulang tiap pemeriksaan: pencabutan keanggotaan langsung berlaku.
 */
final class PolicyAuthorizer implements Authorizer
{
    /** @var array<string, bool> memo izin peran, per request */
    private array $rolePermissionMemo = [];

    public function __construct(
        private readonly UserDirectory $users,
        private readonly MembershipLookup $memberships,
    ) {}

    public function allows(?string $userId, string $permission, ?ResourceContext $context = null): bool
    {
        if ($userId === null || ! $this->users->isActive($userId)) {
            return false;
        }

        if ($context === null) {
            return true;
        }

        $personId = $this->memberships->personIdForUser($userId);

        if ($this->sharedWith($userId, $personId, $context, $permission)) {
            return true;
        }

        $isOwner = $personId !== null && $context->ownerPersonId !== null && $context->ownerPersonId === $personId;

        if ($context->householdId === null) {
            return $isOwner;
        }

        $role = $this->memberships->roleKeyFor($userId, $context->householdId);
        if ($role === null) {
            return false;
        }

        if ($context->classification->isOwnerOnly()) {
            return $isOwner;
        }

        return $this->roleHas($role, $permission);
    }

    public function authorize(?string $userId, string $permission, ?ResourceContext $context = null): void
    {
        if (! $this->allows($userId, $permission, $context)) {
            throw new AuthorizationException('Anda tidak memiliki akses ke resource ini.');
        }
    }

    private function roleHas(string $roleKey, string $permission): bool
    {
        $key = $roleKey.'|'.$permission;

        return $this->rolePermissionMemo[$key] ??= DB::table('role_permissions')
            ->join('roles', 'roles.id', '=', 'role_permissions.role_id')
            ->join('permissions', 'permissions.id', '=', 'role_permissions.permission_id')
            ->where('roles.key', $roleKey)
            ->where('permissions.key', $permission)
            ->exists();
    }

    private function sharedWith(string $userId, ?string $personId, ResourceContext $context, string $permission): bool
    {
        if ($context->resourceType === null || $context->resourceId === null) {
            return false;
        }

        if ($this->isShareManagement($permission)) {
            return false;
        }

        $levels = $this->isReadPermission($permission) ? ['view', 'edit'] : ['edit'];
        $householdIds = $this->memberships->activeHouseholdIdsForUser($userId);

        return DB::table('data_sharing_policies')
            ->where('resource_type', $context->resourceType)
            ->where('resource_id', $context->resourceId)
            ->whereIn('permission', $levels)
            ->whereNull('revoked_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where(function ($q) use ($userId, $personId, $householdIds) {
                $q->where(fn ($w) => $w->where('grantee_type', 'user')->where('grantee_id', $userId));
                if ($personId !== null) {
                    $q->orWhere(fn ($w) => $w->where('grantee_type', 'person')->where('grantee_id', $personId));
                }
                if ($householdIds !== []) {
                    $q->orWhere(fn ($w) => $w->where('grantee_type', 'household')->whereIn('grantee_id', $householdIds));
                }
            })
            ->exists();
    }

    private function isReadPermission(string $permission): bool
    {
        return str_ends_with($permission, '.view') || str_ends_with($permission, '.read');
    }

    /** Hak mengelola/berbagi/menghapus tidak pernah diwariskan lewat berbagi. */
    private function isShareManagement(string $permission): bool
    {
        foreach (['.manage', '.delete', '.share', '.invite', '.approve', '.post'] as $suffix) {
            if (str_ends_with($permission, $suffix)) {
                return true;
            }
        }

        return false;
    }
}
