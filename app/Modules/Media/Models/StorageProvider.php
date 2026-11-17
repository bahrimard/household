<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $name
 * @property string $kind
 * @property array<string, mixed>|null $config
 * @property bool $is_default
 */
class StorageProvider extends Model
{
    use HasUuids;

    protected $table = 'storage_providers';

    protected $guarded = [];

    /** Rahasia tidak pernah ikut tersalin ke JSON/array. */
    protected $hidden = ['config'];

    protected function casts(): array
    {
        return ['config' => 'encrypted:array', 'is_default' => 'boolean'];
    }
}
