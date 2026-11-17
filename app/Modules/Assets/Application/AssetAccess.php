<?php

declare(strict_types=1);

namespace App\Modules\Assets\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetOwner;
use App\Modules\Family\Contracts\MembershipLookup;
use App\Shared\Domain\DataClassification;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Otorisasi aset (PRD §2.2, §14.4). Keanggotaan rumah tangga TIDAK otomatis memberi kepemilikan atau hak ubah:
 *  - izin peran (assets.*) tetap wajib;
 *  - aset yang punya pemilik tercatat hanya boleh diubah/dinilai/dilepas oleh pemiliknya atau pengelola rumah tangga
 *    (peran owner/admin); anggota biasa yang bukan pemilik hanya dapat melihat;
 *  - aset berklasifikasi "private" hanya terlihat dan terkelola oleh para pemiliknya (peran owner/admin pun tidak otomatis).
 */
final class AssetAccess
{
    private const MANAGER_ROLES = ['owner', 'admin'];

    public function __construct(
        private readonly Authorizer $authorizer,
        private readonly MembershipLookup $memberships,
    ) {}

    public function context(Asset $asset, string $userId): ResourceContext
    {
        $personId = $this->memberships->personIdForUser($userId);
        $ownerIds = $this->ownerIds($asset->id);
        $isOwner = $personId !== null && in_array($personId, $ownerIds, true);
        $classification = $asset->classification === 'private' ? DataClassification::Private : DataClassification::Shared;

        return ResourceContext::resource('asset', $asset->id, $asset->household_id, $isOwner ? $personId : ($ownerIds[0] ?? null), $classification);
    }

    public function canView(Asset $asset, string $userId): bool
    {
        return $this->authorizer->allows($userId, 'assets.view', $this->context($asset, $userId));
    }

    /** @throws AuthorizationException */
    public function authorize(string $permission, Asset $asset, string $userId): void
    {
        $context = $this->context($asset, $userId);
        $this->authorizer->authorize($userId, $permission, $context);

        if ($permission === 'assets.view') {
            return;
        }
        $ownerIds = $this->ownerIds($asset->id);
        if ($ownerIds === []) {
            return; // milik bersama rumah tangga
        }
        $personId = $this->memberships->personIdForUser($userId);
        if ($personId !== null && in_array($personId, $ownerIds, true)) {
            return;
        }
        if (in_array($this->memberships->roleKeyFor($userId, $asset->household_id), self::MANAGER_ROLES, true)) {
            return;
        }
        throw new AuthorizationException('Aset ini dimiliki anggota tertentu; hanya pemilik atau pengelola rumah tangga yang dapat mengubahnya.');
    }

    public function can(string $permission, Asset $asset, string $userId): bool
    {
        try {
            $this->authorize($permission, $asset, $userId);

            return true;
        } catch (AuthorizationException) {
            return false;
        }
    }

    /**
     * Batasi query aset ke yang boleh dilihat pengguna: aset "shared" atau aset "private" milik person pengguna.
     *
     * @template TModel of Asset
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function visible(Builder $query, string $userId): Builder
    {
        $personId = $this->memberships->personIdForUser($userId);

        return $query->where(function (Builder $q) use ($personId) {
            $q->where('assets.classification', 'shared');
            if ($personId !== null) {
                $q->orWhereIn('assets.id', AssetOwner::query()->where('person_id', $personId)->select('asset_id'));
            }
        });
    }

    /** @return list<string> */
    public function ownerIds(string $assetId): array
    {
        return AssetOwner::query()->where('asset_id', $assetId)->orderBy('created_at')->orderBy('id')->pluck('person_id')->map(fn ($v) => (string) $v)->all();
    }
}
