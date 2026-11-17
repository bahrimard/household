<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Contracts\TransactionReader;
use App\Modules\Assets\Application\AssetQueries;
use App\Modules\Assets\Application\CategoryService;
use App\Modules\Assets\Application\DepreciationPlanner;
use App\Modules\Assets\Application\DepreciationRunner;
use App\Modules\Assets\Application\MaintenanceService;
use App\Modules\Assets\Application\ValuationService;
use App\Modules\Assets\Domain\AssetCondition;
use App\Modules\Assets\Domain\DepreciationMethod;
use App\Modules\Assets\Http\Requests\AssetRules;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\AssetDisposal;
use App\Modules\Assets\Models\AssetOwner;
use App\Modules\Assets\Models\AssetValuation;
use App\Modules\Assets\Models\DepreciationSchedule;
use App\Modules\Assets\Models\MaintenanceRecord;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Modules\Family\Contracts\PersonDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\View\View;

final class AssetController extends AssetsController
{
    public function index(Request $request, AssetQueries $queries, CategoryService $categories): View
    {
        $h = $this->household('assets.view');
        $filters = $request->validate([
            'category_id' => ['nullable', 'uuid'],
            'status' => ['nullable', 'in:active,sold,disposed,written_off'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        $today = $this->today($h);
        $page = $queries->paginate($h, $this->userId(), $filters, 25, $today);

        return view('assets::index', [
            'assets' => $page,
            'rows' => $page->getCollection()->map(fn (Asset $a) => $queries->row($a)),
            'summary' => $queries->summary($h, $this->userId(), $today),
            'categories' => $categories->listFor($h, false),
            'filters' => $filters,
            'canManage' => $this->can('assets.manage', ResourceContext::household($h)),
        ]);
    }

    public function create(Request $request, AccountDirectory $accounts, CategoryService $categories, PersonDirectory $people, TransactionReader $transactions): View
    {
        $h = $this->household('assets.manage');
        $mode = $request->query('mode') === 'register' ? 'register' : 'new';
        $transaction = null;
        $transactionId = (string) $request->query('transaction', '');
        if ($transactionId !== '') {
            $transaction = $transactions->find($h, $transactionId);
        }

        return view('assets::create', [
            'mode' => $transaction !== null || $transactionId !== '' ? 'register' : $mode,
            'transaction' => $transaction,
            'transactionId' => $transactionId,
            'unlinkedPurchases' => $transactions->unlinkedAssetPurchases($h),
            'categories' => $categories->listFor($h),
            'assetAccounts' => array_values(array_filter($accounts->postableAccounts($h, 'asset'), fn ($a) => ! $a->isCash && ! $a->isContra)),
            'paymentAccounts' => array_values(array_filter(array_merge($accounts->postableAccounts($h, 'asset'), $accounts->postableAccounts($h, 'liability')), fn ($a) => ! $a->isContra)),
            'members' => $people->membersOf($h),
            'conditions' => AssetCondition::options(),
            'methods' => array_combine(DepreciationMethod::values(), array_map(fn (DepreciationMethod $m) => $m->label(), DepreciationMethod::cases())),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $h = $this->household('assets.manage');
        $data = $request->validate(AssetRules::acquisition());
        [$asset] = $this->assets->acquire($h, $this->userId(), $data + ['owners' => $this->ownersFrom($request)], $request->header('Idempotency-Key') ?: (string) $request->input('idempotency_key', ''));

        return redirect()->route('assets.show', $asset->id)->with('status', 'Aset dicatat. Jurnal perolehan dan jadwal penyusutan sudah dibuat.');
    }

    public function register(Request $request): RedirectResponse
    {
        $h = $this->household('assets.manage');
        $data = $request->validate(AssetRules::registration());
        $asset = $this->assets->registerFromTransaction($h, $this->userId(), $data['transaction_id'], $data + ['owners' => $this->ownersFrom($request)]);

        return redirect()->route('assets.show', $asset->id)->with('status', 'Transaksi pembelian didaftarkan sebagai aset (tanpa jurnal ganda); jadwal penyusutan dibuat.');
    }

    public function show(
        string $asset,
        DepreciationPlanner $planner,
        PersonDirectory $people,
        MaintenanceService $maintenance,
        CategoryService $categories,
    ): View {
        $model = $this->asset('assets.view', $asset);
        $today = $this->today($model->household_id);
        $owners = AssetOwner::query()->where('asset_id', $model->id)->orderBy('created_at')->get();
        $names = $people->findMany($owners->pluck('person_id')->map(fn ($v) => (string) $v)->all());
        $book = $model->isActive() ? $planner->bookValueAt($model, $today) : null;
        $uid = $this->userId();
        $schedule = DepreciationSchedule::query()->where('asset_id', $model->id)->orderBy('period_no')->get();
        $valuations = AssetValuation::query()->where('asset_id', $model->id)->orderByDesc('valued_on')->orderByDesc('created_at')->get();
        $records = MaintenanceRecord::query()->where('asset_id', $model->id)->orderByDesc('performed_on')->get();
        $disposal = AssetDisposal::query()->where('asset_id', $model->id)->first();

        return view('assets::show', [
            'asset' => $model,
            'category' => $categories->listFor($model->household_id, false)->firstWhere('id', $model->category_id),
            'owners' => $owners, 'ownerNames' => $names,
            'schedule' => $schedule, 'valuations' => $valuations, 'maintenance' => $records,
            'maintenanceTotal' => $maintenance->totalCost($model->id),
            'disposal' => $disposal,
            'book' => $book,
            'today' => $today,
            'canManage' => $this->access->can('assets.manage', $model, $uid),
            'canDispose' => $model->isActive() && $this->access->can('assets.dispose', $model, $uid),
            'canValuate' => $model->isActive() && $this->access->can('assets.valuate', $model, $uid),
            'members' => $people->membersOf($model->household_id),
            'valuationTypes' => ValuationService::TYPES,
            'conditions' => AssetCondition::options(),
            'methods' => array_combine(DepreciationMethod::values(), array_map(fn (DepreciationMethod $m) => $m->label(), DepreciationMethod::cases())),
            'history' => $this->history($model, $valuations, $records, $schedule, $disposal),
        ]);
    }

    public function update(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset('assets.manage', $asset);
        $data = $request->validate(AssetRules::details());
        $this->assets->update($model->household_id, $this->userId(), $model->id, $data);

        return back()->with('status', 'Data aset diperbarui.');
    }

    public function owners(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset('assets.manage', $asset);
        $request->validate([
            'owners' => ['nullable', 'array', 'max:20'], 'owners.*.person_id' => ['required_with:owners', 'uuid'], 'owners.*.percent' => ['required_with:owners'],
            'owner_percent' => ['nullable', 'array', 'max:50'], 'owner_percent.*' => ['nullable', 'string', 'max:10'],
        ]);
        $this->assets->replaceOwners($model->household_id, $this->userId(), $model->id, $this->ownersFrom($request));

        return back()->with('status', 'Kepemilikan aset diperbarui.');
    }

    public function revise(Request $request, string $asset): RedirectResponse
    {
        $model = $this->asset('assets.manage', $asset);
        $data = $request->validate([
            'useful_life_months' => ['required', 'integer', 'min:1', 'max:1200'], 'salvage_value' => ['nullable', AssetRules::MONEY],
            'depreciation_method' => ['nullable', 'in:'.implode(',', DepreciationMethod::values())], 'declining_factor' => ['nullable', 'numeric', 'gt:0', 'max:5'],
        ]);
        $this->assets->reviseDepreciation($model->household_id, $this->userId(), $model->id, $data);

        return back()->with('status', 'Estimasi penyusutan direvisi untuk periode berikutnya; riwayat yang sudah diposting tidak berubah.');
    }

    public function runDepreciation(DepreciationRunner $runner): RedirectResponse
    {
        $h = $this->household('assets.manage');
        $report = $runner->run($h, $this->today($h), $this->userId());
        $message = "Penyusutan diposting: {$report['posted']} baris; dilewati: {$report['skipped']}.";
        $redirect = back()->with('status', $message);

        return $report['skipped'] > 0
            ? $redirect->withErrors(['depreciation' => implode(' ', array_map(fn ($d) => "{$d['asset']} periode {$d['period_no']}: {$d['reason']}", array_slice($report['details'], 0, 5)))])
            : $redirect;
    }

    private function today(string $householdId): string
    {
        $tz = app(HouseholdDirectory::class)->findHousehold($householdId)->timezone ?? 'UTC';

        return CarbonImmutable::now($tz)->format('Y-m-d');
    }

    /**
     * Riwayat aset dari data modul ini sendiri (tanpa isi catatan): perolehan, valuasi, pemeliharaan, penyusutan, pelepasan.
     *
     * @param  Collection<int, AssetValuation>  $valuations
     * @param  Collection<int, MaintenanceRecord>  $maintenance
     * @param  Collection<int, DepreciationSchedule>  $schedule
     * @return list<array{date: string, text: string}>
     */
    private function history(Asset $asset, $valuations, $maintenance, $schedule, ?AssetDisposal $disposal): array
    {
        $events = [['date' => $asset->acquisition_date->format('Y-m-d'), 'text' => 'Aset diperoleh'.($asset->acquisition_transaction_id !== null ? ' (tertaut ke transaksi)' : '')]];
        foreach ($valuations as $v) {
            $events[] = ['date' => $v->valued_on->format('Y-m-d'), 'text' => 'Valuasi '.$v->type.' dicatat'];
        }
        foreach ($maintenance as $m) {
            $events[] = ['date' => $m->performed_on->format('Y-m-d'), 'text' => 'Pemeliharaan: '.$m->description];
        }
        foreach ($schedule->where('status', DepreciationSchedule::POSTED) as $s) {
            $events[] = ['date' => $s->period_end->format('Y-m-d'), 'text' => 'Penyusutan periode '.$s->period_no.' diposting'];
        }
        if ($disposal !== null) {
            $events[] = ['date' => $disposal->disposed_on->format('Y-m-d'), 'text' => 'Aset dilepas ('.$disposal->disposal_type.')'];
        }
        usort($events, fn (array $a, array $b) => strcmp($b['date'], $a['date']));

        return array_slice($events, 0, 40);
    }
}
