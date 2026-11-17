<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use App\Shared\Domain\DataClassification;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property string $id
 * @property string $household_id
 * @property string $owner_person_id
 * @property string|null $uploaded_by_user_id
 * @property string $type
 * @property string $disk
 * @property string $path
 * @property string|null $thumb_path
 * @property string $original_name
 * @property string|null $caption
 * @property string $mime
 * @property int $size
 * @property string $sha256
 * @property CarbonImmutable|null $captured_at
 * @property string $status
 * @property string $classification
 * @property string|null $storage_provider_id
 * @property string|null $activity_id
 * @property CarbonImmutable $created_at
 */
class MediaAsset extends Model
{
    use HasUuids;

    protected $table = 'media_assets';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['captured_at' => 'immutable_datetime', 'created_at' => 'immutable_datetime', 'size' => 'integer'];
    }

    public function classificationEnum(): DataClassification
    {
        return DataClassification::from($this->classification);
    }

    /** @return HasOne<MediaMetadata, $this> */
    public function metadata(): HasOne
    {
        return $this->hasOne(MediaMetadata::class, 'media_asset_id');
    }

    /** @return HasMany<MediaExternalLink, $this> */
    public function externalLinks(): HasMany
    {
        return $this->hasMany(MediaExternalLink::class, 'media_asset_id');
    }

    /** @return HasMany<UploadJob, $this> */
    public function uploadJobs(): HasMany
    {
        return $this->hasMany(UploadJob::class, 'media_asset_id');
    }

    public function takenAt(): CarbonImmutable
    {
        return $this->captured_at ?? $this->created_at;
    }
}
