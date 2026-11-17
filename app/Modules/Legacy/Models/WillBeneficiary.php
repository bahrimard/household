<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string|null $person_id
 * @property string $name
 * @property string|null $share_percent
 * @property string|null $share_description
 * @property string|null $notes
 */
class WillBeneficiary extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['name' => 'encrypted', 'share_description' => 'encrypted', 'notes' => 'encrypted'];
    }
}
