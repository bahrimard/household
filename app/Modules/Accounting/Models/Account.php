<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property ?string $parent_id
 * @property string $code
 * @property string $name
 * @property string $type
 * @property bool $is_contra
 * @property bool $is_cash
 * @property bool $is_postable
 * @property bool $is_system
 * @property bool $is_active
 * @property string $currency
 * @property ?string $description
 * @property int $sort_order
 * @property int $version
 */
class Account extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'is_contra' => 'boolean', 'is_cash' => 'boolean', 'is_postable' => 'boolean',
            'is_system' => 'boolean', 'is_active' => 'boolean', 'sort_order' => 'integer', 'version' => 'integer',
        ];
    }
}
