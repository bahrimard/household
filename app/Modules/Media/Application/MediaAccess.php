<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Modules\Media\Models\MediaAsset;
use App\Shared\Domain\DataClassification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Aturan akses media di atas Authorizer:
 *  - Private/HighlySensitive: hanya pemilik (person) atau penerima berbagi eksplisit (SharingPolicies); owner/admin rumah tangga TIDAK otomatis.
 *  - Anak (child): hanya media miliknya, yang dibagikan kepadanya, atau milik aktivitas yang ia ikuti.
 *  - Media berstatus karantina/gagal tidak pernah dapat diunduh.
 *  - GPS hanya terlihat oleh pemilik media.
 */
final class MediaAccess
{
    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
    ) {}

    public function role(string $userId, string $householdId): ?string
    {
        return $this->memberships->roleKeyFor($userId, $householdId);
    }

    public function personId(string $userId): ?string
    {
        return $this->memberships->personIdForUser($userId);
    }

    public function context(MediaAsset $asset): ResourceContext
    {
        return ResourceContext::resource('media_asset', $asset->id, $asset->household_id, $asset->owner_person_id, $asset->classificationEnum());
    }

    public function isOwner(string $userId, MediaAsset $asset): bool
    {
        return $this->personId($userId) === $asset->owner_person_id;
    }

    public function canUpload(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'media.upload', ResourceContext::household($householdId));
    }

    public function canViewGallery(string $userId, string $householdId): bool
    {
        return $this->authorizer->allows($userId, 'media.view', ResourceContext::household($householdId));
    }

    public function canView(string $userId, MediaAsset $asset): bool
    {
        if (! $this->authorizer->allows($userId, 'media.view', $this->context($asset))) {
            return false;
        }
        if ($this->isOwner($userId, $asset) || $this->role($userId, $asset->household_id) !== 'child') {
            return true;
        }

        // Anak: harus dibagikan eksplisit atau milik aktivitas yang ia ikuti (dan bukan Private/HighlySensitive milik orang lain).
        return $this->isSharedWith($userId, $asset) || $this->childInActivity($userId, $asset);
    }

    public function canDownload(string $userId, MediaAsset $asset): bool
    {
        return $asset->status === 'ready' && $this->canView($userId, $asset);
    }

    public function canManage(string $userId, MediaAsset $asset): bool
    {
        if (! $this->canView($userId, $asset)) {
            return false;
        }
        if ($this->authorizer->allows($userId, 'media.manage', $this->context($asset))) {
            return true;
        }

        return $this->isOwner($userId, $asset) && $this->canUpload($userId, $asset->household_id);
    }

    public function seesGps(string $userId, MediaAsset $asset): bool
    {
        return $this->isOwner($userId, $asset);
    }

    /** Dibagikan eksplisit kepada pengguna (bukan sekadar anggota rumah tangga): dievaluasi sebagai resource Private. */
    public function isSharedWith(string $userId, MediaAsset $asset): bool
    {
        if ($this->isOwner($userId, $asset)) {
            return false;
        }
        $ctx = ResourceContext::resource('media_asset', $asset->id, $asset->household_id, $asset->owner_person_id, DataClassification::Private);

        return $this->authorizer->allows($userId, 'media.view', $ctx);
    }

    private function childInActivity(string $userId, MediaAsset $asset): bool
    {
        $personId = $this->personId($userId);
        if ($personId === null || $asset->activity_id === null || $asset->classificationEnum()->isOwnerOnly()) {
            return false;
        }

        return DB::table('activity_participants')->where('activity_id', $asset->activity_id)->where('person_id', $personId)->exists();
    }

    /** Daftar media yang boleh dilihat pengguna (disaring di SQL; tiap baris tetap divalidasi canView di pemanggil bila perlu). @return Builder<MediaAsset> */
    public function visibleQuery(string $userId, string $householdId): Builder
    {
        $query = MediaAsset::query()->where('media_assets.household_id', $householdId);
        if (! $this->canViewGallery($userId, $householdId)) {
            return $query->whereRaw('1 = 0');
        }

        $personId = $this->personId($userId);
        $isChild = $this->role($userId, $householdId) === 'child';

        $query->where(function (Builder $w) use ($personId, $isChild) {
            if ($personId !== null) {
                $w->orWhere('media_assets.owner_person_id', $personId)
                    ->orWhereIn('media_assets.id', DB::table('media_shares')->select('media_asset_id')->where('person_id', $personId));
            }
            $w->orWhere(function (Builder $x) use ($isChild, $personId) {
                $x->whereIn('media_assets.classification', ['shared', 'restricted']);
                if ($isChild) {
                    $personId === null
                        ? $x->whereRaw('1 = 0')
                        : $x->whereIn('media_assets.activity_id', DB::table('activity_participants')->select('activity_id')->where('person_id', $personId));
                }
            });
        });

        // Hanya yang siap tampil; pemilik masih melihat miliknya yang dikarantina/gagal.
        return $query->where(function (Builder $s) use ($personId) {
            $s->where('media_assets.status', 'ready');
            if ($personId !== null) {
                $s->orWhere('media_assets.owner_person_id', $personId);
            }
        });
    }
}
