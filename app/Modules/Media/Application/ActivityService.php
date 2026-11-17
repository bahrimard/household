<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Media\Models\ActivityPlace;
use App\Modules\Media\Models\ActivityRecord;
use App\Modules\Media\Models\MediaAsset;
use App\Modules\Planning\Contracts\EventDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aktivitas keluarga (PRD §12.4, §14.2): poros referensi silang antara acara kalender, peserta, pengeluaran, media, dan tempat.
 * Anak hanya melihat aktivitas yang ia ikuti. Semua resource dibatasi rumah tangga aktif (anti-IDOR).
 */
final class ActivityService
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
        private readonly MediaAccess $mediaAccess,
        private readonly Auditor $auditor,
    ) {}

    public function canView(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'activities.view', ResourceContext::household($householdId));
    }

    public function canManage(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'activities.manage', ResourceContext::household($householdId));
    }

    public function canDelete(string $userId, ActivityRecord $activity): bool
    {
        return $this->canManage($userId, $activity->household_id)
            && ($activity->created_by_user_id === $userId || in_array($this->memberships->roleKeyFor($userId, $activity->household_id), ['owner', 'admin'], true));
    }

    /** @return Builder<ActivityRecord> */
    public function visibleQuery(string $userId, string $householdId): Builder
    {
        $query = ActivityRecord::query()->where('activity_records.household_id', $householdId);
        if (! $this->canView($userId, $householdId)) {
            return $query->whereRaw('1 = 0');
        }
        if ($this->memberships->roleKeyFor($userId, $householdId) === 'child') {
            $personId = $this->memberships->personIdForUser($userId);
            $personId === null
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('activity_records.id', DB::table('activity_participants')->select('activity_id')->where('person_id', $personId));
        }

        return $query;
    }

    public function find(string $userId, string $householdId, string $activityId): ?ActivityRecord
    {
        return $this->visibleQuery($userId, $householdId)->where('activity_records.id', $activityId)->first();
    }

    /**
     * @param  array<string, mixed>  $data  title, kind, description, starts_on, ends_on, status
     * @param  list<string>  $participants  person id
     */
    public function create(string $userId, string $householdId, array $data, array $participants = []): ActivityRecord
    {
        if (! $this->canManage($userId, $householdId)) {
            throw new AuthorizationException('Anda tidak dapat membuat aktivitas.');
        }
        $attrs = $this->attributes($data);
        $people = $this->validPeople($householdId, $participants);
        $self = $this->memberships->personIdForUser($userId);
        if ($self !== null && ! in_array($self, $people, true)) {
            $people[] = $self;
        }

        return DB::transaction(function () use ($userId, $householdId, $attrs, $people) {
            $activity = ActivityRecord::query()->create($attrs + ['household_id' => $householdId, 'created_by_user_id' => $userId]);
            $this->syncPeople($activity, $people);
            $this->auditor->record('activity.created', $householdId, 'activity', $activity->id, ['kind' => $activity->kind, 'participants' => count($people)], $userId);

            return $activity;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  list<string>  $participants
     */
    public function update(string $userId, ActivityRecord $activity, array $data, array $participants): ActivityRecord
    {
        $this->assertManage($userId, $activity);
        $attrs = $this->attributes($data);
        $people = $this->validPeople($activity->household_id, $participants);

        return DB::transaction(function () use ($userId, $activity, $attrs, $people) {
            $activity->fill($attrs)->save();
            $this->syncPeople($activity, $people);
            $this->auditor->record('activity.updated', $activity->household_id, 'activity', $activity->id, ['status' => $activity->status, 'participants' => count($people)], $userId);

            return $activity->refresh();
        });
    }

    public function delete(string $userId, ActivityRecord $activity): void
    {
        if (! $this->canDelete($userId, $activity)) {
            throw new AuthorizationException('Anda tidak dapat menghapus aktivitas ini.');
        }
        DB::transaction(function () use ($userId, $activity) {
            $this->unlinkEvent($activity);
            $this->auditor->record('activity.deleted', $activity->household_id, 'activity', $activity->id, [], $userId);
            $activity->delete();   // media.activity_id menjadi NULL (nullOnDelete); media tidak ikut terhapus
        });
    }

    public function addPlace(string $userId, ActivityRecord $activity, string $name, ?string $lat, ?string $lng): ActivityPlace
    {
        $this->assertManage($userId, $activity);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 255) {
            throw new DomainRuleViolation('Nama tempat wajib diisi (maks. 255 karakter).', 'name');
        }
        foreach ([[$lat, 90, 'Lintang'], [$lng, 180, 'Bujur']] as [$value, $max, $label]) {
            if ($value !== null && $value !== '' && (! is_numeric($value) || abs((float) $value) > $max)) {
                throw new DomainRuleViolation("{$label} tidak valid.", $label === 'Lintang' ? 'lat' : 'lng');
            }
        }

        $place = ActivityPlace::query()->create([
            'activity_id' => $activity->id, 'name' => $name,
            'lat' => ($lat === null || $lat === '') ? null : $lat, 'lng' => ($lng === null || $lng === '') ? null : $lng,
            'position' => (int) ActivityPlace::query()->where('activity_id', $activity->id)->max('position') + 1,
        ]);
        $this->auditor->record('activity.place_added', $activity->household_id, 'activity', $activity->id, [], $userId);

        return $place;
    }

    public function removePlace(string $userId, ActivityRecord $activity, string $placeId): void
    {
        $this->assertManage($userId, $activity);
        ActivityPlace::query()->where('activity_id', $activity->id)->whereKey($placeId)->delete();
        $this->auditor->record('activity.place_removed', $activity->household_id, 'activity', $activity->id, [], $userId);
    }

    /** Tautkan media (milik/izin kelola pengguna) ke aktivitas. */
    public function attachMedia(string $userId, ActivityRecord $activity, MediaAsset $asset): void
    {
        $this->assertManage($userId, $activity);
        if ($asset->household_id !== $activity->household_id || ! $this->mediaAccess->canManage($userId, $asset)) {
            throw new AuthorizationException('Anda tidak dapat menautkan media ini.');
        }
        $asset->update(['activity_id' => $activity->id]);
        $this->auditor->record('activity.media_attached', $activity->household_id, 'activity', $activity->id, ['media_asset_id' => $asset->id], $userId);
    }

    public function detachMedia(string $userId, ActivityRecord $activity, MediaAsset $asset): void
    {
        $this->assertManage($userId, $activity);
        if ($asset->activity_id !== $activity->id || ! $this->mediaAccess->canManage($userId, $asset)) {
            throw new AuthorizationException('Anda tidak dapat melepas media ini.');
        }
        $asset->update(['activity_id' => null]);
        $this->auditor->record('activity.media_detached', $activity->household_id, 'activity', $activity->id, ['media_asset_id' => $asset->id], $userId);
    }

    /** Tautkan/lepas acara kalender (hanya acara yang terlihat oleh pengguna di rumah tangga yang sama). */
    public function linkEvent(string $userId, ActivityRecord $activity, ?string $eventId): void
    {
        $this->assertManage($userId, $activity);
        if (! app()->bound(EventDirectory::class)) {
            throw new DomainRuleViolation('Integrasi kalender belum aktif.', 'event_id');
        }
        $events = app(EventDirectory::class);

        if ($eventId !== null && $events->find($userId, $activity->household_id, $eventId) === null) {
            throw new DomainRuleViolation('Acara tidak ditemukan.', 'event_id');
        }

        DB::transaction(function () use ($userId, $activity, $eventId, $events) {
            $this->unlinkEvent($activity);
            if ($eventId !== null) {
                $events->linkActivity($activity->household_id, $eventId, $activity->id);
            }
            $activity->update(['event_id' => $eventId]);
            $this->auditor->record('activity.event_linked', $activity->household_id, 'activity', $activity->id, ['event_id' => $eventId], $userId);
        });
    }

    private function unlinkEvent(ActivityRecord $activity): void
    {
        if ($activity->event_id !== null && app()->bound(EventDirectory::class)) {
            app(EventDirectory::class)->linkActivity($activity->household_id, $activity->event_id, null);
        }
    }

    private function assertManage(string $userId, ActivityRecord $activity): void
    {
        if (! $this->canManage($userId, $activity->household_id) || $this->find($userId, $activity->household_id, $activity->id) === null) {
            throw new AuthorizationException('Anda tidak dapat mengubah aktivitas ini.');
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function attributes(array $data): array
    {
        $title = trim((string) ($data['title'] ?? ''));
        if ($title === '') {
            throw new DomainRuleViolation('Judul aktivitas wajib diisi.', 'title');
        }
        $kind = (string) ($data['kind'] ?? 'event');
        if (! array_key_exists($kind, ActivityRecord::KINDS)) {
            throw new DomainRuleViolation('Jenis aktivitas tidak valid.', 'kind');
        }
        $status = (string) ($data['status'] ?? 'planned');
        if (! array_key_exists($status, ActivityRecord::STATUSES)) {
            throw new DomainRuleViolation('Status aktivitas tidak valid.', 'status');
        }
        $starts = (string) ($data['starts_on'] ?? '');
        $ends = isset($data['ends_on']) && $data['ends_on'] !== '' ? (string) $data['ends_on'] : null;
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $starts) !== 1) {
            throw new DomainRuleViolation('Tanggal mulai tidak valid.', 'starts_on');
        }
        if ($ends !== null && $ends < $starts) {
            throw new DomainRuleViolation('Tanggal selesai tidak boleh sebelum tanggal mulai.', 'ends_on');
        }

        return [
            'title' => mb_substr($title, 0, 255), 'kind' => $kind, 'status' => $status,
            'description' => isset($data['description']) && $data['description'] !== '' ? (string) $data['description'] : null,
            'starts_on' => $starts, 'ends_on' => $ends,
        ];
    }

    /**
     * @param  list<string>  $personIds
     * @return list<string>
     */
    private function validPeople(string $householdId, array $personIds): array
    {
        $out = [];
        foreach (array_unique(array_map('strval', $personIds)) as $personId) {
            if (! $this->memberships->isActiveMemberPerson($personId, $householdId)) {
                throw new DomainRuleViolation('Peserta harus anggota aktif rumah tangga ini.', 'participants');
            }
            $out[] = $personId;
        }

        return $out;
    }

    /** @param  list<string>  $people */
    private function syncPeople(ActivityRecord $activity, array $people): void
    {
        DB::table('activity_participants')->where('activity_id', $activity->id)->whereNotIn('person_id', $people)->delete();
        foreach ($people as $personId) {
            DB::table('activity_participants')->insertOrIgnore(['activity_id' => $activity->id, 'person_id' => $personId, 'created_at' => now()]);
        }
    }
}
