<?php

declare(strict_types=1);

namespace App\Modules\Family\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property string $id
 */
class Person extends Model
{
    use HasUuids, SoftDeletes;

    protected $table = 'persons';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['birth_date' => 'date', 'death_date' => 'date', 'is_deceased' => 'boolean'];
    }
}
