<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $legacy_contact_id
 * @property string $requester_user_id
 * @property string|null $owner_user_id
 * @property string $owner_person_id
 * @property string $reason
 * @property string $scope
 * @property string $status
 * @property Carbon $requested_at
 * @property Carbon $wait_until
 * @property Carbon|null $decided_at
 * @property Carbon|null $access_expires_at
 * @property array<int, array{type: string, id: string, policy_id: string}>|null $granted
 */
class EmergencyAccessRequest extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected $hidden = ['reason'];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'requested_at' => 'datetime', 'wait_until' => 'datetime', 'decided_at' => 'datetime', 'access_expires_at' => 'datetime',
            'granted' => 'array',
        ];
    }
}
