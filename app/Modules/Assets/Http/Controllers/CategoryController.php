<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Assets\Application\AssetAccounts;
use App\Modules\Assets\Application\CategoryService;
use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Http\Requests\AssetRules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

final class CategoryController extends AssetsController
{
    public function index(CategoryService $categories): View
    {
        $h = $this->household('assets.view');

        return view('assets::categories', [
            'categories' => $categories->listFor($h, false), 'householdId' => $h,
            'canManage' => $this->can('assets.manage', ResourceContext::household($h)),
            'methods' => array_combine(DepreciationMethod::values(), array_map(fn (DepreciationMethod $m) => $m->label(), DepreciationMethod::cases())),
            'accountCodes' => AssetAccounts::ASSET_ACCOUNTS,
        ]);
    }

    public function store(Request $request, CategoryService $categories): RedirectResponse
    {
        $h = $this->household('assets.manage');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'default_useful_life_months' => ['nullable', 'integer', 'min:0', 'max:1200'],
            'default_method' => ['nullable', 'in:'.implode(',', DepreciationMethod::values())], 'salvage_percent' => ['nullable', AssetRules::PERCENT],
            'is_depreciable' => ['nullable', 'boolean'], 'default_asset_account_code' => ['nullable', 'string', 'max:20'], 'market_decay_percent' => ['nullable', AssetRules::PERCENT],
        ]);
        $categories->create($h, $this->userId(), $data);

        return back()->with('status', 'Kategori ditambahkan.');
    }

    public function toggle(string $category, CategoryService $categories): RedirectResponse
    {
        $h = $this->household('assets.manage');
        abort_unless(preg_match('/^[0-9a-f-]{36}$/i', $category) === 1, 404);
        $categories->toggle($h, $this->userId(), $category);

        return back()->with('status', 'Status kategori diperbarui.');
    }
}
