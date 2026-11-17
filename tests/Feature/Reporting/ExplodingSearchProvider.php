<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Contracts\SearchProvider;
use RuntimeException;

final class ExplodingSearchProvider implements SearchProvider
{
    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        throw new RuntimeException('provider rusak: rahasia-internal');
    }
}
