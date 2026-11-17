<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Assets\Application\PriceAdvisorService;
use App\Modules\Assets\Domain\PricingPolicy;
use App\Modules\Assets\Http\Requests\AssetRules;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Asisten harga jual minimum (PRD §7.3). Hanya menghitung; tidak menulis apa pun. */
final class AdvisorController extends AssetsController
{
    public function show(Request $request, string $asset, PriceAdvisorService $advisor): View
    {
        $model = $this->asset('assets.view', $asset);
        $params = $request->validate(AssetRules::advisor());
        $result = null;
        $error = null;
        if ($params !== []) {
            try {
                $result = $advisor->advise($model, $params);
            } catch (DomainRuleViolation $e) {
                $error = $e->getMessage();
            }
        } elseif ($model->isActive()) {
            $result = $advisor->advise($model);
        }

        return view('assets::advisor', ['asset' => $model, 'result' => $result, 'error' => $error, 'params' => $params, 'policies' => PricingPolicy::options()]);
    }
}
