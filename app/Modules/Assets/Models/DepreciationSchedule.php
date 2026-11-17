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
 * @property int $period_no
 * @property CarbonImmutable $period_start
 * @property CarbonImmutable $period_end
 * @property string $amount
 * @property string $accumulated
 * @property string $book_value_after
 * @property string $status
 * @property ?string $journal_entry_id
 * @property ?CarbonImmutable $posted_at
 * @property ?string $skip_reason
 */
class DepreciationSchedule extends Model
{
    use HasUuids;

    public const SCHEDULED = 'scheduled';

    public const POSTED = 'posted';

    public const SKIPPED = 'skipped';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'period_start' => 'immutable_date:Y-m-d', 'period_end' => 'immutable_date:Y-m-d',
            'posted_at' => 'immutable_datetime', 'period_no' => 'integer',
        ];
    }
}
