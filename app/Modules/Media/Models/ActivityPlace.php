<?php

declare(strict_types=1);

namespace App\Modules\Media\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $activity_id
 * @property string $name
 * @property string|null $lat
 * @property string|null $lng
 * @property int $position
 */
class ActivityPlace extends Model
{
    use HasUuids;

    protected $table = 'activity_places';

    protected $guarded = [];
}
