<?php

declare(strict_types=1);

namespace App\Modules\Reporting\Http\Controllers;

use App\Modules\Family\Contracts\CurrentHousehold;
use App\Modules\Reporting\Application\GlobalSearch;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class SearchController
{
    public function index(Request $request, GlobalSearch $search, CurrentHousehold $current): View
    {
        $data = $request->validate(['q' => ['nullable', 'string', 'max:200']]);
        $householdId = $current->requireId();

        // Otorisasi per hasil dilakukan provider masing-masing modul (rumah tangga + izin); lihat SearchProvider.
        $outcome = $search->search((string) $request->user()->getAuthIdentifier(), $householdId, (string) ($data['q'] ?? ''));

        return view('reporting::search', $outcome + ['minLength' => GlobalSearch::MIN_LENGTH]);
    }
}
