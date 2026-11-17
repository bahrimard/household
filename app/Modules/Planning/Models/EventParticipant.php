<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $event_id
 * @property string $person_id
 * @property string $rsvp
 */
class EventParticipant extends Model
{
    use HasUuids;

    protected $table = 'event_participants';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['responded_at' => 'immutable_datetime'];
    }
}
