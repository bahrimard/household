<?php

declare(strict_types=1);

namespace App\Modules\Communication\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $household_id
 * @property string $child_person_id
 * @property string $policy
 */
class ChildPolicy extends Model
{
    use HasUuids;

    protected $table = 'child_chat_policies';

    protected $guarded = [];
}
