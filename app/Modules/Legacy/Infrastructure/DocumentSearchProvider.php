<?php

declare(strict_types=1);

namespace App\Modules\Legacy\Infrastructure;

use App\Modules\Legacy\Application\DocumentService;
use App\Modules\Legacy\Models\Document;
use App\Modules\Reporting\Contracts\SearchProvider;
use App\Modules\Reporting\Data\SearchResult;

/**
 * Pencarian dokumen: HANYA judul dokumen yang boleh dilihat pengguna (disaring Authorizer).
 * Isi dokumen, catatan, dan wasiat tidak pernah diindeks.
 */
final class DocumentSearchProvider implements SearchProvider
{
    public function __construct(private readonly DocumentService $documents) {}

    public function search(string $userId, string $householdId, string $query, int $limit = 10): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $out = [];
        foreach ($this->documents->visibleTo($userId, $householdId) as $document) {
            if (! $this->matches($document, $query)) {
                continue;
            }
            $out[] = new SearchResult('Dokumen', $document->title, $document->category, route('documents.show', $document->id));
            if (count($out) >= $limit) {
                break;
            }
        }

        return $out;
    }

    private function matches(Document $document, string $query): bool
    {
        return mb_stripos($document->title, $query) !== false;
    }
}
