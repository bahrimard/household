<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Infrastructure\GuardianLookup;
use App\Modules\Location\Models\LocationPermission;
use App\Shared\Domain\DataClassification;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Gerbang akses lokasi. Seluruh keputusan dibaca langsung dari database pada setiap pemanggilan
 * (tanpa cache), sehingga pencabutan izin/keanggotaan berlaku seketika.
 *
 * Melihat lokasi orang lain memerlukan SEMUANYA:
 *  1. pemanggil dan pemilik lokasi sama-sama anggota aktif rumah tangga yang diminta;
 *  2. persetujuan eksplisit aktif (belum dicabut/kedaluwarsa) dengan cakupan yang tepat;
 *  3. keputusan Authorizer untuk `location.view` pada resource HighlySensitive (peran saja TIDAK cukup).
 */
final class LocationAccess
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly Authorizer $authorizer,
        private readonly GuardianLookup $guardians,
    ) {}

    public function isMember(string $userId, string $householdId): bool
    {
        return $this->memberships->roleKeyFor($userId, $householdId) !== null;
    }

    public function roleOf(string $userId, string $householdId): ?string
    {
        return $this->memberships->roleKeyFor($userId, $householdId);
    }

    public function contextFor(string $subjectUserId, string $householdId, LocationScope $scope): ResourceContext
    {
        $personId = $this->memberships->personIdForUser($subjectUserId) ?? $subjectUserId;

        return ResourceContext::resource($scope->resourceType(), $personId, $householdId, $personId, DataClassification::HighlySensitive);
    }

    public function canView(string $viewerUserId, string $subjectUserId, string $householdId, LocationScope $scope): bool
    {
        if (! $this->isMember($viewerUserId, $householdId) || ! $this->isMember($subjectUserId, $householdId)) {
            return false;
        }
        if ($viewerUserId === $subjectUserId) {
            // Pemilik selalu dapat melihat datanya sendiri (Authorizer: kepemilikan resource HighlySensitive).
            return $this->authorizer->allows($viewerUserId, 'location.view', $this->contextFor($subjectUserId, $householdId, $scope));
        }

        $consented = LocationPermission::query()->active()
            ->where('household_id', $householdId)
            ->where('subject_user_id', $subjectUserId)
            ->where('viewer_user_id', $viewerUserId)
            ->where('scope', $scope->value)
            ->exists();
        if (! $consented) {
            return false;
        }

        return $this->authorizer->allows($viewerUserId, 'location.view', $this->contextFor($subjectUserId, $householdId, $scope));
    }

    /** @throws AuthorizationException */
    public function assertCanView(string $viewerUserId, string $subjectUserId, string $householdId, LocationScope $scope): void
    {
        if (! $this->canView($viewerUserId, $subjectUserId, $householdId, $scope)) {
            throw new AuthorizationException('Anda tidak memiliki persetujuan untuk melihat lokasi ini.');
        }
    }

    public function canShare(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'location.share', ResourceContext::household($householdId));
    }

    /** @throws AuthorizationException */
    public function assertCanShare(string $userId, string $householdId): void
    {
        $this->authorizer->authorize($userId, 'location.share', ResourceContext::household($householdId));
        if (! $this->isMember($userId, $householdId)) {
            throw new AuthorizationException('Anda bukan anggota rumah tangga ini.');
        }
    }

    public function isGuardianOf(string $guardianUserId, string $childUserId, string $householdId): bool
    {
        return $this->authorizer->allows($guardianUserId, 'location.manage_child', ResourceContext::household($householdId))
            && $this->guardians->isGuardianOf($guardianUserId, $childUserId, $householdId);
    }

    /**
     * Anak-anak yang dikelola pemanggil di rumah tangga ini.
     *
     * @return list<string> user id
     */
    public function managedChildren(string $guardianUserId, string $householdId): array
    {
        if (! $this->authorizer->allows($guardianUserId, 'location.manage_child', ResourceContext::household($householdId))) {
            return [];
        }

        $out = [];
        foreach ($this->people->memberUserIds($householdId) as $userId) {
            if ($this->guardians->isGuardianOf($guardianUserId, $userId, $householdId)) {
                $out[] = $userId;
            }
        }

        return $out;
    }
}
