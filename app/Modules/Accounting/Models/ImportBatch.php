<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $household_id
 * @property string $user_id
 * @property string $filename
 * @property string $format
 * @property string $status
 * @property list<string> $headers
 * @property array<string, mixed> $mapping
 * @property array<string, mixed> $options
 * @property int $total_rows
 * @property int $valid_rows
 * @property int $duplicate_rows
 * @property int $error_rows
 * @property int $committed_rows
 */
class ImportBatch extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['headers' => 'array', 'mapping' => 'array', 'options' => 'array', 'committed_at' => 'datetime', 'rolled_back_at' => 'datetime'];
    }
}
