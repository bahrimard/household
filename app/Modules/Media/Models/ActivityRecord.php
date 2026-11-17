<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property string $id
 * @property string $household_id
 * @property string $title
 * @property string $kind
 * @property string|null $description
 * @property CarbonImmutable $starts_on
 * @property CarbonImmutable|null $ends_on
 * @property string|null $event_id
 * @property string $status
 * @property string|null $created_by_user_id
 */
class ActivityRecord extends Model
{
    use HasUuids;

    public const KINDS = ['vacation' => 'Liburan', 'event' => 'Acara', 'school' => 'Sekolah', 'medical' => 'Kesehatan', 'maintenance' => 'Perawatan rumah', 'religious' => 'Keagamaan', 'other' => 'Lainnya'];

    public const STATUSES = ['planned' => 'Direncanakan', 'ongoing' => 'Berlangsung', 'completed' => 'Selesai', 'cancelled' => 'Dibatalkan'];

    protected $table = 'activity_records';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['starts_on' => 'immutable_date', 'ends_on' => 'immutable_date'];
    }

    /** @return HasMany<ActivityPlace, $this> */
    public function places(): HasMany
    {
        return $this->hasMany(ActivityPlace::class, 'activity_id')->orderBy('position');
    }

    /** @return HasMany<MediaAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(MediaAsset::class, 'activity_id');
    }

    /** @return HasMany<MediaExternalLink, $this> */
    public function externalLinks(): HasMany
    {
        return $this->hasMany(MediaExternalLink::class, 'activity_id');
    }
}
