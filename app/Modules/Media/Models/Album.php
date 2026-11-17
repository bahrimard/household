<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/**
 * @property string $id
 * @property string $household_id
 * @property string $name
 * @property string|null $description
 * @property string|null $created_by_user_id
 */
class Album extends Model
{
    use HasUuids;

    protected $table = 'albums';

    protected $guarded = [];

    /** @return BelongsToMany<MediaAsset, $this> */
    public function assets(): BelongsToMany
    {
        return $this->belongsToMany(MediaAsset::class, 'album_items', 'album_id', 'media_asset_id')->withPivot(['position', 'added_at']);
    }
}
