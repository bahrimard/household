<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Assets\Application\DisposalService;
use App\Modules\Assets\Http\Requests\AssetRules;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Penjualan/pelepasan aset dengan pratinjau jurnal (PRD §7.4). */
final class DisposalController extends AssetsController
{
    public function create(Request $request, string $asset, DisposalService $disposals, AccountDirectory $accounts): View
    {
        $model = $this->asset('assets.dispose', $asset);
        $preview = null;
        $previewError = null;
        $input = $request->validate(['disposed_on' => ['nullable', 'date_format:Y-m-d']] + array_diff_key(AssetRules::disposal(), ['disposed_on' => 1]));
        if (! $model->isActive()) {
            return view('assets::dispose', ['asset' => $model, 'preview' => null, 'previewError' => 'Aset ini sudah dilepas.', 'input' => $input, 'accounts' => []]);
        }
        if (($input['disposed_on'] ?? null) !== null) {
            try {
                $preview = $disposals->preview($model, $input);
            } catch (DomainRuleViolation $e) {
                $previewError = $e->getMessage();
            }
        }

        return view('assets::dispose', [
            'asset' => $model, 'preview' => $preview, 'previewError' => $previewError, 'input' => $input,
            'accounts' => array_values(array_filter($accounts->postableAccounts($model->household_id, 'asset'), fn ($a) => ! $a->isContra && $a->id !== $model->asset_account_id)),
        ]);
    }

    public function store(Request $request, string $asset, DisposalService $disposals): RedirectResponse
    {
        $model = $this->asset('assets.dispose', $asset);
        $data = $request->validate(AssetRules::disposal());
        $disposals->dispose($model->household_id, $this->userId(), $model->id, $data);

        return redirect()->route('assets.show', $model->id)->with('status', 'Aset dilepas. Jurnal pelepasan sudah diposting dan sisa penyusutan dihentikan.');
    }
}
