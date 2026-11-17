<?php

declare(strict_types=1);

namespace App\Modules\Assets\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $asset_id
 * @property string $household_id
 * @property CarbonImmutable $disposed_on
 * @property string $disposal_type
 * @property string $proceeds
 * @property string $selling_costs
 * @property string $accumulated_at_disposal
 * @property string $book_value_at_disposal
 * @property string $gain_loss
 * @property ?string $proceeds_account_id
 * @property ?string $counterparty
 * @property ?string $transaction_id
 * @property ?string $journal_entry_id
 * @property ?string $notes
 * @property string $created_by
 */
class AssetDisposal extends Model
{
    use HasUuids;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['disposed_on' => 'immutable_date:Y-m-d'];
    }
}
