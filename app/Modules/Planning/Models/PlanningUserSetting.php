<?php

declare(strict_types=1);

namespace App\Modules\Planning\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $user_id
 * @property bool $email_enabled
 * @property string|null $google_household_id
 */
class PlanningUserSetting extends Model
{
    protected $table = 'planning_user_settings';

    protected $primaryKey = 'user_id';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['email_enabled' => 'boolean', 'google_last_synced_at' => 'immutable_datetime'];
    }
}
