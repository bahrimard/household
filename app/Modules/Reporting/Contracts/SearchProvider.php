<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Contracts;

use App\Modules\Reporting\Data\SearchResult;

/**
 * Setiap modul yang datanya dapat dicari mendaftarkan implementasi dengan tag "search-provider":
 * `$this->app->tag([MyProvider::class], SearchProvider::TAG)`. Provider WAJIB memfilter dengan rumah tangga
 * aktif dan memeriksa izin pengguna (jangan membocorkan data privat/sangat sensitif).
 */
interface SearchProvider
{
    public const TAG = 'search-provider';

    /** @return list<SearchResult> paling banyak $limit hasil */
    public function search(string $userId, string $householdId, string $query, int $limit = 10): array;
}
