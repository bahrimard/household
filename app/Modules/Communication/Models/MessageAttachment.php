<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $media_asset_id
 * @property string $file_name
 * @property string $mime
 * @property int $size_bytes
 */
class MessageAttachment extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['file_name' => 'encrypted'];
    }
}
