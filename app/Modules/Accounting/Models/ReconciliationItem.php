<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $reconciliation_id
 * @property string $journal_line_id
 */
class ReconciliationItem extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $guarded = [];
}
