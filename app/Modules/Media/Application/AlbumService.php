<?php

declare(strict_types=1);

namespace App\Modules\Media\Application;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Media\Models\Album;
use App\Modules\Media\Models\MediaAsset;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/** Album: kumpulan media. Isi album yang tampil selalu disaring oleh aturan akses media pemirsa. */
final class AlbumService
{
    public function __construct(
        private readonly MediaAccess $access,
        private readonly Authorizer $authorizer,
        private readonly Auditor $auditor,
    ) {}

    public function create(string $userId, string $householdId, string $name, ?string $description): Album
    {
        if (! $this->access->canUpload($userId, $householdId)) {
            throw new AuthorizationException('Anda tidak dapat membuat album.');
        }
        $name = trim($name);
        if ($name === '') {
            throw new DomainRuleViolation('Nama album wajib diisi.', 'name');
        }

        $album = Album::query()->create(['household_id' => $householdId, 'name' => mb_substr($name, 0, 160), 'description' => $description, 'created_by_user_id' => $userId]);
        $this->auditor->record('album.created', $householdId, 'album', $album->id, [], $userId);

        return $album;
    }

    public function addItem(string $userId, Album $album, MediaAsset $asset): void
    {
        if (! $this->access->canUpload($userId, $album->household_id)) {
            throw new AuthorizationException('Anda tidak dapat mengubah album.');
        }
        if ($asset->household_id !== $album->household_id || ! $this->access->canView($userId, $asset)) {
            throw new AuthorizationException('Media tidak dapat ditambahkan.');
        }
        DB::table('album_items')->insertOrIgnore([
            'album_id' => $album->id, 'media_asset_id' => $asset->id,
            'position' => (int) DB::table('album_items')->where('album_id', $album->id)->max('position') + 1, 'added_at' => now(),
        ]);
        $this->auditor->record('album.item_added', $album->household_id, 'album', $album->id, ['media_asset_id' => $asset->id], $userId);
    }

    public function removeItem(string $userId, Album $album, MediaAsset $asset): void
    {
        if (! $this->canEdit($userId, $album)) {
            throw new AuthorizationException('Anda tidak dapat mengubah album.');
        }
        DB::table('album_items')->where('album_id', $album->id)->where('media_asset_id', $asset->id)->delete();
        $this->auditor->record('album.item_removed', $album->household_id, 'album', $album->id, ['media_asset_id' => $asset->id], $userId);
    }

    public function delete(string $userId, Album $album): void
    {
        if (! $this->canEdit($userId, $album)) {
            throw new AuthorizationException('Anda tidak dapat menghapus album.');
        }
        $this->auditor->record('album.deleted', $album->household_id, 'album', $album->id, [], $userId);
        $album->delete();
    }

    public function canEdit(string $userId, Album $album): bool
    {
        return $album->created_by_user_id === $userId
            || $this->authorizer->allows($userId, 'media.manage', ResourceContext::household($album->household_id));
    }

    /** @return Builder<MediaAsset> media dalam album yang boleh dilihat pemirsa */
    public function visibleItems(string $userId, Album $album): Builder
    {
        return $this->access->visibleQuery($userId, $album->household_id)
            ->whereIn('media_assets.id', DB::table('album_items')->select('media_asset_id')->where('album_id', $album->id));
    }
}
