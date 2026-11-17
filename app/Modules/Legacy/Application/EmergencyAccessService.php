<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Application;

use App\Modules\Access\Contracts\SharingPolicies;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Family\Contracts\PersonDirectory;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Legacy\Domain\EmergencyAccessRules as Rules;
use App\Modules\Legacy\Infrastructure\SafeNotifier;
use App\Modules\Legacy\Models\Document;
use App\Modules\Legacy\Models\EmergencyAccessRequest;
use App\Modules\Legacy\Models\LegacyContact;
use App\Modules\Legacy\Models\Will;
use App\Shared\Domain\DomainRuleViolation;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Alur akses darurat (PRD §9.3, Skenario E):
 *  kontak mengajukan → pemilik diberi tahu → pemilik dapat menolak selama menunggu → bila tidak ditolak sampai
 *  `wait_until`, perintah terjadwal menyetujui otomatis dan memberi akses BACA sementara ke dokumen/wasiat bertanda
 *  legacy_shareable lewat SharingPolicies (Authorizer tidak diubah). Tidak ada akses sebelum disetujui.
 * Setiap langkah dicatat di Auditor dan di emergency_access_events (append-only, halaman jejak).
 */
final class EmergencyAccessService
{
    public function __construct(
        private readonly SharingPolicies $sharing,
        private readonly MembershipLookup $memberships,
        private readonly PersonDirectory $people,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
        private readonly SafeNotifier $notifier,
    ) {}

    // ---- Pengajuan ----

    public function request(string $requesterUserId, string $contactId, string $reason, ?string $scope = null): EmergencyAccessRequest
    {
        $contact = LegacyContact::query()->find($contactId);
        // Hanya pengguna yang ditunjuk sebagai kontak yang boleh mengajukan; tidak bisa atas nama orang lain.
        if ($contact === null || $contact->contact_user_id !== $requesterUserId) {
            $this->auditor->record('legacy.emergency_request_denied', null, 'legacy_contact', $contactId, ['reason' => 'bukan kontak'], $requesterUserId);
            throw new AuthorizationException('Anda bukan kontak yang ditunjuk.');
        }
        if (! $contact->isActive()) {
            throw new DomainRuleViolation('Penunjukan Anda sebagai kontak sudah dicabut.');
        }
        if ($this->users->find($requesterUserId)?->isActive() !== true) {
            throw new AuthorizationException('Akun tidak aktif.');
        }
        $reason = trim($reason);
        if (mb_strlen($reason) < 10 || mb_strlen($reason) > 2000) {
            throw new DomainRuleViolation('Alasan wajib diisi (10 sampai 2000 karakter).', 'reason');
        }
        $scope = Rules::resolveScope($contact->scope, $scope);
        $ownerUserId = $contact->owner_user_id ?? $this->people->userIdForPerson($contact->owner_person_id);
        if ($ownerUserId === null || $this->users->find($ownerUserId)?->isActive() !== true) {
            throw new DomainRuleViolation('Pemilik tidak dapat dihubungi.');
        }

        $open = EmergencyAccessRequest::query()->where('legacy_contact_id', $contact->id)->whereIn('status', [Rules::PENDING, Rules::APPROVED])->exists();
        if ($open) {
            throw new DomainRuleViolation('Sudah ada permintaan yang berjalan untuk penunjukan ini.');
        }

        $now = CarbonImmutable::now();
        $request = DB::transaction(function () use ($contact, $requesterUserId, $reason, $scope, $ownerUserId, $now) {
            $request = EmergencyAccessRequest::query()->create([
                'legacy_contact_id' => $contact->id,
                'requester_user_id' => $requesterUserId,
                'owner_user_id' => $ownerUserId,
                'owner_person_id' => $contact->owner_person_id,
                'reason' => $reason,
                'scope' => $scope,
                'status' => Rules::PENDING,
                'requested_at' => CarbonImmutable::instance($now),
                'wait_until' => CarbonImmutable::instance(Rules::waitUntil($now, $contact->waiting_period_days)),
            ]);
            $this->event($request->id, 'requested', $requesterUserId, ['scope' => $scope, 'wait_until' => $request->wait_until->toIso8601String()]);
            $this->auditor->record('legacy.emergency_requested', null, 'emergency_request', $request->id, [
                'contact_id' => $contact->id, 'scope' => $scope, 'wait_until' => $request->wait_until->toIso8601String(),
            ], $requesterUserId);

            return $request;
        });

        $name = $this->users->find($requesterUserId)->name ?? 'Seseorang';
        $this->notifier->notify($ownerUserId, 'legacy.emergency_requested', 'Permintaan akses darurat', $name.' meminta akses darurat ke dokumen warisan Anda. Anda dapat menolaknya sampai '.$request->wait_until->timezone(config('app.timezone'))->format('d M Y H:i').'.', ['request_id' => $request->id], null, '/legacy');
        $this->event($request->id, 'owner_notified', null, []);

        return $request;
    }

    // ---- Keputusan pemilik / pemohon ----

    public function deny(string $requestId, string $ownerUserId): EmergencyAccessRequest
    {
        $request = $this->ownedRequest($requestId, $ownerUserId);
        Rules::assertPending($request->status);

        $request->forceFill(['status' => Rules::DENIED, 'decided_at' => now(), 'decided_by_user_id' => $ownerUserId, 'decision' => 'owner'])->save();
        $this->event($request->id, 'denied', $ownerUserId, []);
        $this->auditor->record('legacy.emergency_denied', null, 'emergency_request', $request->id, [], $ownerUserId);
        $this->notifier->notify($request->requester_user_id, 'legacy.emergency_denied', 'Permintaan akses darurat ditolak', 'Pemilik menolak permintaan akses darurat Anda.', ['request_id' => $request->id], null, '/legacy');

        return $request;
    }

    /** Pemilik menyetujui lebih awal (tanpa menunggu masa tunggu). */
    public function approveByOwner(string $requestId, string $ownerUserId): EmergencyAccessRequest
    {
        $request = $this->ownedRequest($requestId, $ownerUserId);
        Rules::assertPending($request->status);

        return $this->grant($request, $ownerUserId, 'owner');
    }

    public function cancel(string $requestId, string $requesterUserId): EmergencyAccessRequest
    {
        $request = EmergencyAccessRequest::query()->find($requestId);
        if ($request === null || $request->requester_user_id !== $requesterUserId) {
            throw new AuthorizationException('Permintaan tidak ditemukan.');
        }
        Rules::assertPending($request->status);

        $request->forceFill(['status' => Rules::CANCELLED, 'decided_at' => now(), 'decided_by_user_id' => $requesterUserId, 'decision' => null])->save();
        $this->event($request->id, 'cancelled', $requesterUserId, []);
        $this->auditor->record('legacy.emergency_cancelled', null, 'emergency_request', $request->id, [], $requesterUserId);

        return $request;
    }

    // ---- Pemrosesan terjadwal ----

    /** @return array{approved: int, expired: int, stale: int} */
    public function processDue(?DateTimeImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $counts = ['approved' => 0, 'expired' => 0, 'stale' => 0];

        $pending = EmergencyAccessRequest::query()->where('status', Rules::PENDING)->where('wait_until', '<=', CarbonImmutable::instance($now)->addDays(Rules::MANUAL_PENDING_TTL_DAYS))->get();
        foreach ($pending as $request) {
            $contact = LegacyContact::query()->find($request->legacy_contact_id);
            if ($contact === null || ! $contact->isActive()) {
                $this->closeWithoutAccess($request, Rules::CANCELLED, 'contact_revoked');

                continue;
            }
            $waitUntil = DateTimeImmutable::createFromInterface($request->wait_until);
            if (Rules::isDueForAutoApproval($request->status, $contact->activation_policy, $waitUntil, $now)) {
                $this->grant($request, null, 'auto');
                $counts['approved']++;
            } elseif (Rules::isManualRequestStale($request->status, $contact->activation_policy, $waitUntil, $now)) {
                $this->closeWithoutAccess($request, Rules::EXPIRED, 'manual_pending_stale');
                $counts['stale']++;
            }
        }

        foreach (EmergencyAccessRequest::query()->where('status', Rules::APPROVED)->whereNotNull('access_expires_at')->where('access_expires_at', '<=', CarbonImmutable::instance($now))->get() as $request) {
            $this->expireAccess($request);
            $counts['expired']++;
        }

        return $counts;
    }

    // ---- Pencabutan ----

    /** Pemilik mencabut penunjukan: permintaan terbuka ditutup dan berbagi yang sedang aktif dicabut. */
    public function closeOpenRequestsForContact(string $contactId, string $reasonKey, ?string $actorUserId): void
    {
        foreach (EmergencyAccessRequest::query()->where('legacy_contact_id', $contactId)->whereIn('status', [Rules::PENDING, Rules::APPROVED])->get() as $request) {
            $this->closeWithoutAccess($request, Rules::CANCELLED, $reasonKey, $actorUserId);
        }
    }

    /** Berhenti berbagi sebuah resource lewat akses darurat (mis. tanda legacy_shareable dilepas). */
    public function revokeGrantsForResource(string $type, string $resourceId): void
    {
        foreach (EmergencyAccessRequest::query()->where('status', Rules::APPROVED)->get() as $request) {
            $granted = $request->granted ?? [];
            $keep = [];
            foreach ($granted as $g) {
                if ($g['type'] === $type && $g['id'] === $resourceId) {
                    $this->sharing->revoke($g['policy_id'], null);
                } else {
                    $keep[] = $g;
                }
            }
            if (count($keep) !== count($granted)) {
                $request->forceFill(['granted' => $keep])->save();
                $this->event($request->id, 'resource_unshared', null, ['type' => $type]);
            }
        }
    }

    /** Akun pemilik/kontak dihapus: tutup semua permintaan terbuka yang terkait. */
    public function closeOpenRequestsForUser(string $userId): void
    {
        $requests = EmergencyAccessRequest::query()->whereIn('status', [Rules::PENDING, Rules::APPROVED])
            ->where(fn ($q) => $q->where('requester_user_id', $userId)->orWhere('owner_user_id', $userId))->get();
        foreach ($requests as $request) {
            $this->closeWithoutAccess($request, Rules::CANCELLED, 'account_deleted');
        }
    }

    // ---- Pencatatan rilis ----

    /** Dicatat saat dokumen/wasiat dibuka oleh penerima akses darurat (riwayat rilis dokumen, PRD §9.3). */
    public function recordRelease(string $viewerUserId, string $ownerPersonId, string $type, string $resourceId): void
    {
        $request = EmergencyAccessRequest::query()->where('requester_user_id', $viewerUserId)->where('owner_person_id', $ownerPersonId)
            ->where('status', Rules::APPROVED)->where('access_expires_at', '>', now())->first();
        if ($request !== null) {
            $this->event($request->id, $type.'_released', $viewerUserId, ['resource_id' => $resourceId]);
        }
    }

    // ---- Pembacaan ----

    /** @return list<array<string, mixed>> jejak (kejadian) untuk permintaan yang melibatkan pengguna sebagai pemilik atau pemohon */
    public function trailFor(string $userId, int $limit = 200): array
    {
        $personId = $this->memberships->personIdForUser($userId);
        $ids = EmergencyAccessRequest::query()
            ->where(fn ($q) => $q->where('requester_user_id', $userId)->when($personId !== null, fn ($w) => $w->orWhere('owner_person_id', $personId)))
            ->pluck('id');

        return DB::table('emergency_access_events')->whereIn('request_id', $ids)->orderByDesc('created_at')->orderByDesc('id')->limit($limit)
            ->get()->map(fn ($e) => [
                'request_id' => (string) $e->request_id, 'event' => (string) $e->event,
                'actor_user_id' => $e->actor_user_id !== null ? (string) $e->actor_user_id : null,
                'metadata' => json_decode((string) $e->metadata, true) ?: [],
                'created_at' => (string) $e->created_at,
            ])->all();
    }

    // ---- Internal ----

    private function ownedRequest(string $requestId, string $ownerUserId): EmergencyAccessRequest
    {
        $request = EmergencyAccessRequest::query()->find($requestId);
        $personId = $this->memberships->personIdForUser($ownerUserId);
        if ($request === null || $personId === null || $request->owner_person_id !== $personId) {
            throw new AuthorizationException('Permintaan tidak ditemukan.');
        }

        return $request;
    }

    private function grant(EmergencyAccessRequest $request, ?string $decidedBy, string $decision): EmergencyAccessRequest
    {
        $contact = LegacyContact::query()->findOrFail($request->legacy_contact_id);
        $ownerUserId = $request->owner_user_id ?? $this->people->userIdForPerson($request->owner_person_id);
        if ($ownerUserId === null) {
            throw new DomainRuleViolation('Pemilik tidak dapat dihubungi.');
        }
        $now = CarbonImmutable::now();
        $expires = CarbonImmutable::instance(Rules::accessExpiry($now, $contact->access_days));

        DB::transaction(function () use ($request, $decidedBy, $decision, $ownerUserId, $expires) {
            $granted = [];
            $scope = $request->scope;
            if ($scope !== 'wills') {
                foreach (Document::query()->where('owner_person_id', $request->owner_person_id)->where('legacy_shareable', true)->get() as $doc) {
                    $granted[] = ['type' => 'document', 'id' => $doc->id, 'policy_id' => $this->sharing->share(
                        'document', $doc->id, 'user', $request->requester_user_id, 'view', $doc->owner_person_id, $doc->household_id, $ownerUserId, $expires,
                    )];
                }
            }
            if ($scope !== 'documents') {
                foreach (Will::query()->where('owner_person_id', $request->owner_person_id)->where('legacy_shareable', true)->where('status', 'active')->get() as $will) {
                    $granted[] = ['type' => 'will', 'id' => $will->id, 'policy_id' => $this->sharing->share(
                        'will', $will->id, 'user', $request->requester_user_id, 'view', $will->owner_person_id, $will->household_id, $ownerUserId, $expires,
                    )];
                }
            }

            $request->forceFill([
                'status' => Rules::APPROVED, 'decided_at' => now(), 'decided_by_user_id' => $decidedBy, 'decision' => $decision,
                'access_expires_at' => $expires, 'granted' => $granted,
            ])->save();
            $this->event($request->id, $decision === 'auto' ? 'auto_approved' : 'approved', $decidedBy, [
                'resources' => count($granted), 'access_expires_at' => $expires->toIso8601String(),
            ]);
            $this->auditor->record($decision === 'auto' ? 'legacy.emergency_auto_approved' : 'legacy.emergency_approved', null, 'emergency_request', $request->id, [
                'resources' => count($granted), 'access_expires_at' => $expires->toIso8601String(),
            ], $decidedBy ?? $request->requester_user_id);
        });

        $this->notifier->notify($request->requester_user_id, 'legacy.emergency_approved', 'Akses darurat disetujui', 'Anda dapat membaca dokumen warisan yang dibagikan sampai '.$expires->timezone(config('app.timezone'))->format('d M Y H:i').'.', ['request_id' => $request->id], null, '/legacy/archive');
        $this->notifier->notify($ownerUserId, 'legacy.emergency_approved', 'Akses darurat diberikan', 'Akses baca sementara diberikan kepada kontak darurat Anda.', ['request_id' => $request->id], null, '/legacy');

        return $request;
    }

    private function expireAccess(EmergencyAccessRequest $request): void
    {
        foreach ($request->granted ?? [] as $g) {
            $this->sharing->revoke($g['policy_id'], null);
        }
        $request->forceFill(['status' => Rules::EXPIRED])->save();
        $this->event($request->id, 'expired', null, []);
        $this->auditor->record('legacy.emergency_expired', null, 'emergency_request', $request->id, [], $request->requester_user_id);
    }

    private function closeWithoutAccess(EmergencyAccessRequest $request, string $status, string $reasonKey, ?string $actorUserId = null): void
    {
        foreach ($request->granted ?? [] as $g) {
            $this->sharing->revoke($g['policy_id'], $actorUserId);
        }
        $request->forceFill(['status' => $status, 'decided_at' => $request->decided_at ?? now(), 'granted' => []])->save();
        $this->event($request->id, $status === Rules::EXPIRED ? 'expired' : 'closed', $actorUserId, ['reason' => $reasonKey]);
        $this->auditor->record('legacy.emergency_closed', null, 'emergency_request', $request->id, ['reason' => $reasonKey, 'status' => $status], $actorUserId ?? $request->requester_user_id);
    }

    /** @param  array<string, mixed>  $metadata */
    private function event(string $requestId, string $event, ?string $actorUserId, array $metadata): void
    {
        DB::table('emergency_access_events')->insert([
            'id' => (string) Str::uuid7(), 'request_id' => $requestId, 'event' => $event, 'actor_user_id' => $actorUserId,
            'metadata' => json_encode($metadata, JSON_THROW_ON_ERROR), 'created_at' => now(),
        ]);
    }
}
