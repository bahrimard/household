<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $user_id
 * @property string $name
 * @property string $report_key
 * @property array<string, string> $parameters
 * @property string $visibility
 */
class ReportDefinition extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['parameters' => 'array'];
    }
}
