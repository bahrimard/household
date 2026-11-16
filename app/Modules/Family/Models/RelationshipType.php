<?php

declare(strict_types=1);

namespace App\Modules\Family\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 */
class RelationshipType extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_symmetric' => 'boolean', 'is_parental' => 'boolean', 'is_custom' => 'boolean'];
    }
}
