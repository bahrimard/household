<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $transaction_id
 * @property string $account_id
 * @property string $debit
 * @property string $credit
 * @property ?string $memo
 * @property ?string $person_id
 */
class TransactionLine extends Model
{
    use HasUuids;

    protected $guarded = [];
}
