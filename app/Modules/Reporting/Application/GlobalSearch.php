<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Application;

use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pencarian global lintas modul. Setiap provider (tag `search-provider`) bertanggung jawab memfilter rumah
 * tangga dan izin; di sini hanya agregasi yang tahan gangguan:
 *  - provider yang melempar error dilewati (dicatat ke log) dan sisanya tetap ditampilkan;
 *  - anggaran waktu total (ms) dan batas jumlah hasil per provider/total;
 *  - URL hasil dipaksa relatif/same-origin agar provider tidak dapat menyuntikkan tautan eksternal/`javascript:`.
 */
final class GlobalSearch
{
    public const MIN_LENGTH = 2;

    public const MAX_LENGTH = 100;

    /** @return array{groups: array<string, list<SearchResult>>, failed: int, truncated: bool, query: string} */
    public function search(string $userId, string $householdId, string $query): array
    {
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? '');
        $query = mb_substr($query, 0, self::MAX_LENGTH);
        $outcome = ['groups' => [], 'failed' => 0, 'truncated' => false, 'query' => $query];
        if (mb_strlen($query) < self::MIN_LENGTH) {
            return $outcome;
        }

        $budgetMs = (int) config('reporting.search.time_budget_ms', 2000);
        $perProvider = max(1, (int) config('reporting.search.per_provider', 5));
        $maxTotal = max(1, (int) config('reporting.search.max_total', 40));
        $started = hrtime(true);
        $total = 0;

        try {
            /** @var iterable<SearchProvider> $providers */
            $providers = app()->tagged(SearchProvider::TAG);
            foreach ($providers as $provider) {
                if ((hrtime(true) - $started) / 1_000_000 > $budgetMs || $total >= $maxTotal) {
                    $outcome['truncated'] = true;
                    break;
                }

                try {
                    $results = $provider->search($userId, $householdId, $query, $perProvider);
                } catch (Throwable $e) {
                    report($e);
                    $outcome['failed']++;

                    continue;
                }

                foreach (array_slice(array_values($results), 0, $perProvider) as $result) {
                    if (! $result instanceof SearchResult || ! $this->safeUrl($result->url) || $total >= $maxTotal) {
                        continue;
                    }
                    $outcome['groups'][$result->type][] = $result;
                    $total++;
                }
            }
        } catch (Throwable $e) {
            // Gagal membangun provider (mis. dependensi rusak): hasil yang sudah terkumpul tetap dipakai.
            Log::error('Reporting: provider pencarian gagal dibuat.', ['exception' => $e::class]);
            $outcome['failed']++;
        }

        ksort($outcome['groups']);

        return $outcome;
    }

    private function safeUrl(string $url): bool
    {
        if (str_starts_with($url, '/') && ! str_starts_with($url, '//')) {
            return true;
        }
        $host = parse_url($url, PHP_URL_HOST);
        $appHost = parse_url((string) config('app.url'), PHP_URL_HOST);

        return in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true) && is_string($host) && $host === $appHost;
    }
}
