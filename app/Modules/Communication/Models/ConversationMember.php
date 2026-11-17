<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $conversation_id
 * @property string $user_id
 * @property string $role
 */
class ConversationMember extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'left_at' => 'datetime', 'last_read_at' => 'datetime'];
    }
}
