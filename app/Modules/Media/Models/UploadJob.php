<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property string $id
 * @property string $household_id
 * @property string $media_asset_id
 * @property string|null $user_id
 * @property string $target
 * @property string $status
 * @property int $attempts
 * @property int $max_attempts
 * @property string|null $last_error
 * @property array<string, mixed>|null $params
 * @property string|null $external_link_id
 */
class UploadJob extends Model
{
    use HasUuids;

    protected $table = 'upload_jobs';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'params' => 'array', 'attempts' => 'integer', 'max_attempts' => 'integer',
            'next_attempt_at' => 'immutable_datetime', 'started_at' => 'immutable_datetime', 'finished_at' => 'immutable_datetime',
        ];
    }

    /** @return BelongsTo<MediaAsset, $this> */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_asset_id');
    }
}
