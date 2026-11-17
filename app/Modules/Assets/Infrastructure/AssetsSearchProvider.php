<?php

declare(strict_types=1);

namespace App\Modules\Assets\Infrastructure;

use App\Modules\Access\Contracts\Authorizer;
use App\Modules\Access\Data\ResourceContext;
use App\Modules\Assets\Application\AssetQueries;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;
use App\Shared\Support\Format;

/** Pencarian global aset: hanya rumah tangga aktif, hanya bila berizin assets.view, dan tanpa aset privat milik orang lain. */
final class AssetsSearchProvider implements SearchProvider
{
    public function __construct(private readonly Authorizer $authorizer, private readonly AssetQueries $queries) {}

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '' || ! $this->authorizer->allows($userId, 'assets.view', ResourceContext::household($householdId))) {
            return [];
        }
        $results = [];
        foreach ($this->queries->query($householdId, $userId, ['q' => $query])->limit($limit)->get() as $asset) {
            $results[] = new SearchResult(
                'Aset', $asset->name,
                (string) $asset->getAttribute('category_name').' · '.Format::money($asset->acquisition_cost, $asset->currency).' · '.$asset->status,
                route('assets.show', $asset->id),
            );
        }

        return $results;
    }
}
