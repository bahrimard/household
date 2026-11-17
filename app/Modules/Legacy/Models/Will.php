<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $owner_person_id
 * @property string|null $household_id
 * @property string $title
 * @property Carbon|null $updated_at
 * @property Carbon|null $created_at
 * @property string $status
 * @property string|null $current_version_id
 * @property bool $legacy_shareable
 */
class Will extends Model
{
    use HasUuids, SoftDeletes;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['legacy_shareable' => 'boolean'];
    }

    /** @return HasMany<WillVersion, $this> */
    public function versions(): HasMany
    {
        return $this->hasMany(WillVersion::class)->orderByDesc('version_number');
    }
}
