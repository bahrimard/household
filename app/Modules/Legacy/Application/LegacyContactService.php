<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Modules\Legacy\Infrastructure\SafeNotifier;
use App\Modules\Legacy\Models\LegacyContact;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;

/** Penunjukan orang/user kepercayaan (trustee, executor, kontak darurat) oleh pemilik (PRD §9.3). */
final class LegacyContactService
{
    public function __construct(
        private readonly MembershipLookup $memberships,
        private readonly UserDirectory $users,
        private readonly EmergencyAccessService $emergency,
        private readonly Auditor $auditor,
        private readonly SafeNotifier $notifier,
    ) {}

    public function designate(
        string $ownerUserId,
        string $contactEmail,
        string $role,
        string $activationPolicy = Rules::POLICY_AUTO,
        int $waitingPeriodDays = 7,
        int $accessDays = 30,
        string $scope = 'all',
    ): LegacyContact {
        Rules::assertContactSettings($role, $activationPolicy, $waitingPeriodDays, $accessDays, $scope);
        $ownerPerson = $this->memberships->personIdForUser($ownerUserId);
        if ($ownerPerson === null) {
            throw new DomainRuleViolation('Akun Anda belum memiliki identitas person.');
        }

        $contact = $this->users->findByEmail(mb_strtolower(trim($contactEmail)));
        if ($contact === null || ! $contact->isActive()) {
            throw new DomainRuleViolation('Pengguna dengan email tersebut tidak ditemukan. Kontak harus sudah memiliki akun.', 'email');
        }
        if ($contact->id === $ownerUserId) {
            throw new DomainRuleViolation('Anda tidak dapat menunjuk diri sendiri.', 'email');
        }
        if (LegacyContact::query()->where('owner_person_id', $ownerPerson)->where('contact_user_id', $contact->id)->whereNull('revoked_at')->exists()) {
            throw new DomainRuleViolation('Orang ini sudah menjadi kontak Anda.', 'email');
        }

        $record = LegacyContact::query()->create([
            'owner_person_id' => $ownerPerson, 'owner_user_id' => $ownerUserId,
            'contact_user_id' => $contact->id, 'contact_person_id' => $this->memberships->personIdForUser($contact->id),
            'role' => $role, 'activation_policy' => $activationPolicy,
            'waiting_period_days' => $waitingPeriodDays, 'access_days' => $accessDays, 'scope' => $scope,
        ]);
        $this->auditor->record('legacy.contact_designated', null, 'legacy_contact', $record->id, [
            'role' => $role, 'activation_policy' => $activationPolicy, 'waiting_period_days' => $waitingPeriodDays,
        ], $ownerUserId);
        $this->notifier->notify($contact->id, 'legacy.contact_designated', 'Anda ditunjuk sebagai kontak darurat', 'Seseorang menunjuk Anda sebagai kontak kepercayaan untuk dokumen warisannya.', ['contact_id' => $record->id], null, '/legacy');

        return $record;
    }

    public function revoke(string $contactId, string $ownerUserId): void
    {
        $contact = LegacyContact::query()->find($contactId);
        $ownerPerson = $this->memberships->personIdForUser($ownerUserId);
        if ($contact === null || $ownerPerson === null || $contact->owner_person_id !== $ownerPerson) {
            throw new AuthorizationException('Kontak tidak ditemukan.');
        }
        if (! $contact->isActive()) {
            return;
        }
        $contact->forceFill(['revoked_at' => now()])->save();
        $this->emergency->closeOpenRequestsForContact($contact->id, 'contact_revoked', $ownerUserId);
        $this->auditor->record('legacy.contact_revoked', null, 'legacy_contact', $contact->id, [], $ownerUserId);
    }

    /** @return Collection<int, LegacyContact> kontak aktif yang ditunjuk pemilik */
    public function forOwner(string $ownerUserId): Collection
    {
        $person = $this->memberships->personIdForUser($ownerUserId);

        return $person === null ? new Collection : LegacyContact::query()->where('owner_person_id', $person)->whereNull('revoked_at')->orderBy('created_at')->get();
    }

    /** @return Collection<int, LegacyContact> penunjukan aktif terhadap pengguna ini sebagai kontak */
    public function asContact(string $userId): Collection
    {
        return LegacyContact::query()->where('contact_user_id', $userId)->whereNull('revoked_at')->orderBy('created_at')->get();
    }
}
