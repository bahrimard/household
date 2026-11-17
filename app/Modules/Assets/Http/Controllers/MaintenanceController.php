<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\MaintenanceService;
use App\Modules\Assets\Http\Requests\AssetRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

final class MaintenanceController extends AssetsController
{
    public function store(Request $request, string $asset, MaintenanceService $maintenance): RedirectResponse
    {
        $model = $this->asset('assets.manage', $asset);
        $data = $request->validate(AssetRules::maintenance());
        $maintenance->add($model->household_id, $this->userId(), $model->id, $data);

        return back()->with('status', 'Catatan pemeliharaan disimpan.');
    }
}
