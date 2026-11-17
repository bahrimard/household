<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $owner_person_id
 * @property string|null $owner_user_id
 * @property string|null $contact_user_id
 * @property string|null $contact_person_id
 * @property string $role
 * @property string $activation_policy
 * @property int $waiting_period_days
 * @property int $access_days
 * @property string $scope
 * @property Carbon|null $revoked_at
 */
class LegacyContact extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime'];
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }
}
