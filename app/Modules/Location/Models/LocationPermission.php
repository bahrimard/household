<?php

declare(strict_types=1);

namespace App\Modules\Location\Models;

use App\Modules\Location\Domain\ConsentRules;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $subject_user_id
 * @property string $viewer_user_id
 * @property string $scope
 * @property bool $guardian_managed
 * @property ?string $sharing_policy_id
 */
class LocationPermission extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'guardian_managed' => 'boolean',
            'granted_at' => 'datetime',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /** Izin aktif saat ini: tidak dicabut dan belum kedaluwarsa. Selalu dibaca dari DB (tanpa cache). */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
    }

    public function isActive(): bool
    {
        return ConsentRules::isActive($this->revoked_at, $this->expires_at, now());
    }
}
