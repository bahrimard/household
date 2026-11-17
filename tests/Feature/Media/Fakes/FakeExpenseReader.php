<?php

declare(strict_types=1);

namespace Tests\Feature\Media\Fakes;

use App\Modules\Accounting\Contracts\ActivityExpenseReader;
use App\Modules\Accounting\Data\ActivityExpense;

final class FakeExpenseReader implements ActivityExpenseReader
{
    /** @var array<string, list<ActivityExpense>> */
    public array $byActivity = [];

    public function expensesFor(string $householdId, string $activityId): array
    {
        return $this->byActivity[$activityId] ?? [];
    }
}
