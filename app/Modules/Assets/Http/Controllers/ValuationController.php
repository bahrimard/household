<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\ValuationService;
use App\Modules\Assets\Http\Requests\AssetRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class ValuationController extends AssetsController
{
    public function store(Request $request, string $asset, ValuationService $valuations): RedirectResponse
    {
        $model = $this->asset('assets.valuate', $asset);
        $data = $request->validate(AssetRules::valuation());
        $valuations->add($model->household_id, $this->userId(), $model->id, $data);

        return back()->with('status', 'Valuasi dicatat. Nilai ini tidak mengubah buku besar; dipakai sebagai acuan estimasi nilai pasar.');
    }
}
