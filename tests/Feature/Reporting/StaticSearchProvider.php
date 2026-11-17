<?php

declare(strict_types=1);

namespace Tests\Feature\Reporting;

use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;

/** Provider pencarian palsu: hasil statis, merekam argumen. */
final class StaticSearchProvider implements SearchProvider
{
    /** @var list<array{string, string, string, int}> */
    public static array $calls = [];

    /** @var list<SearchResult> */
    public static array $results = [];

    public static int $sleepMicros = 0;

    public static function reset(): void
    {
        self::$calls = [];
        self::$results = [];
        self::$sleepMicros = 0;
    }

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        self::$calls[] = [$userId, $householdId, $query, $limit];
        if (self::$sleepMicros > 0) {
            usleep(self::$sleepMicros);
        }

        return self::$results;
    }
}
