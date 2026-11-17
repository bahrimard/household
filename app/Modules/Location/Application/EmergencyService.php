<?php

declare(strict_types=1);

namespace App\Modules\Location\Application;

use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Identity\Contracts\UserDirectory;
use App\Modules\Location\Domain\Coordinates;
use App\Modules\Location\Domain\LocationScope;
use App\Modules\Location\Models\EmergencyIncident;
use App\Modules\Location\Models\LocationPermission;
use App\Modules\Location\Models\LocationRecord;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;

/**
 * Fitur darurat (PRD §10.4): tombol SOS/check-in membuat insiden berisi lokasi terakhir/terkini, memberi tahu
 * penerima yang sebelumnya diberi cakupan `emergency` (tepat sekali per insiden), walau berbagi langsung mati.
 */
final class EmergencyService
{
    /** Lokasi terakhir dianggap relevan bila direkam dalam rentang ini. */
    public const LAST_KNOWN_WINDOW_HOURS = 24;

    public function __construct(
        private readonly LocationAccess $access,
        private readonly UserDirectory $users,
        private readonly Auditor $auditor,
        private readonly LocationNotifier $notifier,
    ) {}

    /**
     * @param  'sos'|'check_in'  $kind
     * @return array{incident: EmergencyIncident, recipients: list<string>, duplicate: bool}
     */
    public function raise(string $userId, string $householdId, string $kind, mixed $latitude = null, mixed $longitude = null, ?string $message = null, ?string $idempotencyKey = null): array
    {
        $this->access->assertCanShare($userId, $householdId);
        if (! in_array($kind, ['sos', 'check_in'], true)) {
            throw new DomainRuleViolation('Jenis insiden tidak dikenal.', 'kind');
        }

        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = EmergencyIncident::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return ['incident' => $existing, 'recipients' => $this->recipientNames($userId, $householdId), 'duplicate' => true];
            }
        }

        $coordinates = $this->resolveLocation($userId, $householdId, $latitude, $longitude);
        $message = $message !== null && trim($message) !== '' ? mb_substr(trim($message), 0, 500) : null;

        try {
            $incident = EmergencyIncident::query()->create([
                'household_id' => $householdId,
                'user_id' => $userId,
                'kind' => $kind,
                'latitude' => $coordinates?->latitudeString(),
                'longitude' => $coordinates?->longitudeString(),
                'message' => $message,
                'status' => 'open',
                'idempotency_key' => $idempotencyKey ?: null,
            ]);
        } catch (UniqueConstraintViolationException) {
            // Permintaan ganda yang berlomba: kembalikan insiden yang sudah ada tanpa memberi tahu lagi.
            $incident = EmergencyIncident::query()->where('user_id', $userId)->where('idempotency_key', $idempotencyKey)->firstOrFail();

            return ['incident' => $incident, 'recipients' => $this->recipientNames($userId, $householdId), 'duplicate' => true];
        }

        $recipientIds = $this->recipientIds($userId, $householdId);
        $name = $this->users->find($userId)->name ?? 'Seorang anggota';
        $title = $kind === 'sos' ? "SOS dari {$name}" : "Check-in dari {$name}";
        $body = $kind === 'sos'
            ? "{$name} menekan tombol darurat. Buka Keluarga Aman untuk melihat lokasi dan menanggapi."
            : "{$name} memberi kabar bahwa ia aman/sedang check-in.";

        $notified = 0;
        foreach ($recipientIds as $recipientId) {
            if ($this->notifier->send($recipientId, $kind === 'sos' ? 'location.sos' : 'location.check_in', $title, $body, $householdId, route('location.index'), ['incident_id' => $incident->id])) {
                $notified++;
            }
        }
        $incident->forceFill(['notified_count' => $notified])->save();

        $this->auditor->record($kind === 'sos' ? 'location.sos_raised' : 'location.check_in_raised', $householdId, 'emergency_incident', $incident->id, [
            'recipients' => count($recipientIds), 'notified' => $notified, 'has_location' => $coordinates !== null,
        ], $userId);

        return ['incident' => $incident, 'recipients' => $this->recipientNames($userId, $householdId), 'duplicate' => false];
    }

    /**
     * Insiden yang boleh dilihat penonton: miliknya sendiri dan milik anggota yang memberi cakupan emergency aktif.
     *
     * @return Collection<int, EmergencyIncident>
     */
    public function visibleTo(string $viewerUserId, string $householdId, int $limit = 30): Collection
    {
        if (! $this->access->isMember($viewerUserId, $householdId)) {
            throw new AuthorizationException('Anda bukan anggota rumah tangga ini.');
        }

        $subjects = LocationPermission::query()->active()
            ->where('household_id', $householdId)->where('viewer_user_id', $viewerUserId)->where('scope', LocationScope::Emergency->value)
            ->pluck('subject_user_id')->unique()->map(fn ($v) => (string) $v)->all();
        $subjects = array_values(array_filter($subjects, fn (string $id) => $this->access->canView($viewerUserId, $id, $householdId, LocationScope::Emergency)));

        return EmergencyIncident::query()->where('household_id', $householdId)
            ->whereIn('user_id', [$viewerUserId, ...$subjects])
            ->orderByDesc('created_at')->limit($limit)->get();
    }

    public function acknowledge(string $actingUserId, string $householdId, string $incidentId): EmergencyIncident
    {
        $incident = $this->findFor($actingUserId, $householdId, $incidentId, asSubjectAllowed: false);
        if ($incident->status !== 'open') {
            throw new DomainRuleViolation('Insiden ini sudah ditanggapi.');
        }

        $incident->forceFill(['status' => 'acknowledged', 'acknowledged_by_user_id' => $actingUserId, 'acknowledged_at' => now()])->save();
        $this->auditor->record('location.incident_acknowledged', $householdId, 'emergency_incident', $incident->id, [], $actingUserId);

        $responder = $this->users->find($actingUserId)->name ?? 'Seorang anggota';
        $this->notifier->send($incident->user_id, 'location.incident_acknowledged', 'SOS Anda ditanggapi', "{$responder} telah menerima SOS Anda.", $householdId, route('location.index'), ['incident_id' => $incident->id]);

        return $incident;
    }

    public function resolve(string $actingUserId, string $householdId, string $incidentId): EmergencyIncident
    {
        $incident = $this->findFor($actingUserId, $householdId, $incidentId, asSubjectAllowed: true);
        if ($incident->status === 'resolved') {
            throw new DomainRuleViolation('Insiden ini sudah diselesaikan.');
        }

        $incident->forceFill(['status' => 'resolved', 'resolved_by_user_id' => $actingUserId, 'resolved_at' => now()])->save();
        $this->auditor->record('location.incident_resolved', $householdId, 'emergency_incident', $incident->id, [], $actingUserId);

        return $incident;
    }

    /** Nama kontak darurat (penerima cakupan emergency) untuk ditampilkan saat SOS. @return list<string> */
    public function recipientNames(string $userId, string $householdId): array
    {
        $ids = $this->recipientIds($userId, $householdId);
        if ($ids === []) {
            return [];
        }
        $names = array_map(fn ($u) => $u->name, array_values($this->users->findMany($ids)));
        sort($names);

        return $names;
    }

    /** @return list<string> */
    public function recipientIds(string $subjectUserId, string $householdId): array
    {
        $ids = LocationPermission::query()->active()
            ->where('household_id', $householdId)->where('subject_user_id', $subjectUserId)->where('scope', LocationScope::Emergency->value)
            ->pluck('viewer_user_id')->unique()->map(fn ($v) => (string) $v)->all();

        return array_values(array_filter($ids, fn (string $id) => $this->access->canView($id, $subjectUserId, $householdId, LocationScope::Emergency)));
    }

    /** Insiden dalam rumah tangga aktif (anti-IDOR) yang boleh ditanggapi pemanggil. */
    private function findFor(string $actingUserId, string $householdId, string $incidentId, bool $asSubjectAllowed): EmergencyIncident
    {
        /** @var EmergencyIncident $incident */
        $incident = EmergencyIncident::query()->where('household_id', $householdId)->whereKey($incidentId)->firstOrFail();

        $isSubject = $incident->user_id === $actingUserId;
        $allowed = $isSubject
            ? $asSubjectAllowed && $this->access->isMember($actingUserId, $householdId)
            : $this->access->canView($actingUserId, $incident->user_id, $householdId, LocationScope::Emergency);
        if (! $allowed) {
            throw new AuthorizationException('Anda tidak berwenang menanggapi insiden ini.');
        }

        return $incident;
    }

    /** Koordinat dari klien bila diberikan; bila tidak, titik terakhir yang masih relevan. */
    private function resolveLocation(string $userId, string $householdId, mixed $latitude, mixed $longitude): ?Coordinates
    {
        if ($latitude !== null && $latitude !== '' && $longitude !== null && $longitude !== '') {
            return Coordinates::of($latitude, $longitude);
        }

        /** @var LocationRecord|null $last */
        $last = LocationRecord::query()->where('user_id', $userId)->where('household_id', $householdId)
            ->where('recorded_at', '>=', now()->subHours(self::LAST_KNOWN_WINDOW_HOURS))
            ->orderByDesc('recorded_at')->first();

        return $last === null ? null : Coordinates::of($last->latitude, $last->longitude);
    }
}
