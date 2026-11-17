<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $import_batch_id
 * @property int $row_no
 * @property array<string, string> $raw
 * @property ?array<string, mixed> $parsed
 * @property string $status
 * @property ?list<string> $errors
 * @property ?string $hash
 * @property ?string $transaction_id
 */
class ImportRow extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['raw' => 'array', 'parsed' => 'array', 'errors' => 'array', 'row_no' => 'integer'];
    }
}
