<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;

final class SecondSearchProvider implements SearchProvider
{
    /** @var list<SearchResult> */
    public static array $results = [];

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        return self::$results;
    }
}
