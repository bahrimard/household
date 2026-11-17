<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Location\Domain\ConsentRules;
use App\Modules\Location\Domain\ConsentText;
use App\Modules\Location\Models\LocationPermission;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * Persetujuan berbagi lokasi (PRD §10.2): eksplisit, terlihat oleh pemilik lokasi, berbatas waktu atau
 * terus-menerus atas pilihan eksplisit, dapat dicabut, dan hanya untuk penerima yang berwenang.
 * Setiap izin dicerminkan ke kebijakan berbagi Access agar Authorizer ikut memutuskan akses.
 */
final class ConsentService
{
    public function __construct(
        private readonly LocationAccess $access,
        private readonly MembershipLookup $memberships,
        private readonly SharingPolicies $policies,
        private readonly Auditor $auditor,
        private readonly UserDirectory $users,
        private readonly LocationNotifier $notifier,
    ) {}

    /**
     * @param  string  $actingUserId  pemilik lokasi sendiri, atau wali yang bertindak atas nama anak
     * @param  list<string>  $scopes
     * @return list<LocationPermission>
     *
     * @throws AuthorizationException bila pemanggil bukan pemilik lokasi dan bukan wali anak tersebut
     * @throws DomainRuleViolation bila aturan persetujuan dilanggar
     */
    public function grant(
        string $actingUserId,
        string $householdId,
        string $subjectUserId,
        string $viewerUserId,
        array $scopes,
        ?CarbonInterface $expiresAt,
        bool $consentAccepted,
    ): array {
        ConsentRules::assertExplicitConsent($consentAccepted);
        ConsentRules::assertDistinctPeople($subjectUserId, $viewerUserId);
        $parsed = ConsentRules::parseScopes($scopes);
        ConsentRules::assertExpiry($expiresAt, now());

        $guardianManaged = $this->resolveActor($actingUserId, $subjectUserId, $householdId);

        if (! $this->access->isMember($viewerUserId, $householdId)) {
            throw new DomainRuleViolation('Penerima harus anggota aktif rumah tangga ini.', 'viewer_user_id');
        }
        $subjectPersonId = $this->memberships->personIdForUser($subjectUserId)
            ?? throw new DomainRuleViolation('Pemilik lokasi tidak memiliki identitas person.');

        $granted = DB::transaction(function () use ($parsed, $householdId, $subjectUserId, $viewerUserId, $actingUserId, $expiresAt, $guardianManaged, $subjectPersonId) {
            $rows = [];
            foreach ($parsed as $scope) {
                $existing = LocationPermission::query()
                    ->where('household_id', $householdId)->where('subject_user_id', $subjectUserId)
                    ->where('viewer_user_id', $viewerUserId)->where('scope', $scope->value)
                    ->whereNull('revoked_at')->first();
                if ($existing !== null) {
                    $this->close($existing, $actingUserId); // pembaruan = cabut yang lama, buat yang baru
                }

                $policyId = $this->policies->share(
                    $scope->resourceType(), $subjectPersonId, 'user', $viewerUserId, 'view',
                    $subjectPersonId, $householdId, $actingUserId, $expiresAt,
                );

                $rows[] = LocationPermission::query()->create([
                    'household_id' => $householdId,
                    'subject_user_id' => $subjectUserId,
                    'viewer_user_id' => $viewerUserId,
                    'scope' => $scope->value,
                    'consent_version' => ConsentText::VERSION,
                    'granted_by_user_id' => $actingUserId,
                    'guardian_managed' => $guardianManaged,
                    'granted_at' => now(),
                    'expires_at' => $expiresAt,
                    'sharing_policy_id' => $policyId,
                ]);

                $this->auditor->record('location.consent_granted', $householdId, 'location_permission', $rows[array_key_last($rows)]->id, [
                    'subject_user_id' => $subjectUserId, 'viewer_user_id' => $viewerUserId, 'scope' => $scope->value,
                    'expires_at' => $expiresAt?->toIso8601String(), 'guardian_managed' => $guardianManaged,
                    'consent_version' => ConsentText::VERSION,
                ], $actingUserId);
            }

            return $rows;
        });

        $subjectName = $this->users->find($subjectUserId)->name ?? 'Seorang anggota';
        $this->notifier->send(
            $viewerUserId, 'location.consent_granted', 'Lokasi dibagikan kepada Anda',
            "{$subjectName} mengizinkan Anda melihat lokasinya ("
                .implode(', ', array_map(fn ($s) => mb_strtolower($s->label()), $parsed)).').',
            $householdId, route('location.index'),
        );

        return $granted;
    }

    /**
     * Mencabut izin. Pemilik lokasi, wali (untuk anak), atau penerima itu sendiri (melepas) boleh mencabut.
     * Izin yang diatur wali untuk anak tidak dapat dicabut oleh anak itu sendiri.
     *
     * @throws AuthorizationException
     */
    public function revoke(string $actingUserId, string $householdId, string $permissionId): LocationPermission
    {
        /** @var LocationPermission $permission */
        $permission = LocationPermission::query()->where('household_id', $householdId)->whereKey($permissionId)->firstOrFail();

        if (! $this->access->isMember($actingUserId, $householdId)) {
            throw new AuthorizationException('Anda bukan anggota rumah tangga ini.');
        }

        $allowed = match (true) {
            $permission->viewer_user_id === $actingUserId => true,
            $permission->subject_user_id === $actingUserId => ! ($permission->guardian_managed && $this->access->roleOf($actingUserId, $householdId) === 'child'),
            default => $this->access->isGuardianOf($actingUserId, $permission->subject_user_id, $householdId),
        };
        if (! $allowed) {
            throw new AuthorizationException('Anda tidak berwenang mencabut persetujuan ini.');
        }

        if ($permission->revoked_at === null) {
            DB::transaction(function () use ($permission, $actingUserId, $householdId) {
                $this->close($permission, $actingUserId);
                $this->auditor->record('location.consent_revoked', $householdId, 'location_permission', $permission->id, [
                    'subject_user_id' => $permission->subject_user_id, 'viewer_user_id' => $permission->viewer_user_id, 'scope' => $permission->scope,
                ], $actingUserId);
            });
        }

        return $permission->refresh();
    }

    /** Pemilik lokasi mencabut semua izin yang pernah diberikan di satu rumah tangga. */
    public function revokeAllFrom(string $actingUserId, string $householdId, string $subjectUserId): int
    {
        $count = 0;
        LocationPermission::query()->where('household_id', $householdId)->where('subject_user_id', $subjectUserId)->whereNull('revoked_at')->get()
            ->each(function (LocationPermission $p) use ($actingUserId, $householdId, &$count) {
                $this->revoke($actingUserId, $householdId, $p->id);
                $count++;
            });

        return $count;
    }

    /** @return bool apakah bertindak sebagai wali */
    private function resolveActor(string $actingUserId, string $subjectUserId, string $householdId): bool
    {
        if ($actingUserId === $subjectUserId) {
            $this->access->assertCanShare($actingUserId, $householdId);

            return false;
        }

        if (! $this->access->isMember($subjectUserId, $householdId) || ! $this->access->isGuardianOf($actingUserId, $subjectUserId, $householdId)) {
            throw new AuthorizationException('Hanya pemilik lokasi atau walinya yang dapat memberi persetujuan.');
        }

        return true;
    }

    private function close(LocationPermission $permission, string $byUserId): void
    {
        $permission->forceFill(['revoked_at' => now(), 'revoked_by_user_id' => $byUserId])->save();
        if ($permission->sharing_policy_id !== null) {
            $this->policies->revoke($permission->sharing_policy_id, $byUserId);
        }
    }
}
