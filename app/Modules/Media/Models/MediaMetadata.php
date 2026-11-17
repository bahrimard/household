<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $media_asset_id
 * @property int|null $width
 * @property int|null $height
 * @property int|null $duration_seconds
 * @property array<string, mixed>|null $exif
 * @property string|null $gps_lat
 * @property string|null $gps_lng
 */
class MediaMetadata extends Model
{
    use HasUuids;

    protected $table = 'media_metadata';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['exif' => 'array'];
    }
}
