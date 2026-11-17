<?php

declare(strict_types=1);

namespace App\Modules\Assets\Http\Controllers\Api;

use App\Modules\Assets\Application\AssetQueries;
use App\Modules\Assets\Application\DisposalService;
use App\Modules\Assets\Application\PriceAdvisorService;
use App\Modules\Assets\Application\ValuationService;
use App\Modules\Assets\Http\AssetPresenter;
use App\Modules\Assets\Http\Controllers\AssetsController;
use App\Modules\Assets\Http\Requests\AssetRules;
use App\Modules\Assets\Models\Asset;
use App\Modules\Assets\Models\DepreciationSchedule;
use App\Modules\Family\Contracts\HouseholdDirectory;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST: /api/v1/assets/... Menghormati X-Household-Id dan Idempotency-Key (pembuatan aset). */
final class AssetController extends AssetsController
{
    public function index(Request $request, AssetQueries $queries, HouseholdDirectory $households): JsonResponse
    {
        $h = $this->household('assets.view');
        $filters = $request->validate([
            'category_id' => ['nullable', 'uuid'], 'status' => ['nullable', 'in:active,sold,disposed,written_off'],
            'q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $today = CarbonImmutable::now($households->findHousehold($h)->timezone ?? 'UTC')->format('Y-m-d');
        $page = $queries->paginate($h, $this->userId(), $filters, (int) ($filters['per_page'] ?? 25), $today);

        return response()->json([
            'data' => $page->getCollection()->map(fn (Asset $a) => AssetPresenter::make($a, false, $queries->row($a)))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(string $asset, AssetQueries $queries): JsonResponse
    {
        $model = $this->asset('assets.view', $asset);
        $row = $queries->query($model->household_id, $this->userId())->where('assets.id', $model->id)->first();

        return response()->json(['data' => AssetPresenter::make($model, true, $row !== null ? $queries->row($row) : null)]);
    }

    public function store(Request $request): JsonResponse
    {
        $h = $this->household('assets.manage');
        $data = $request->validate(AssetRules::acquisition());
        $key = $request->header('Idempotency-Key') ?: null;

        [$asset, $created] = $this->assets->acquire($h, $this->userId(), $data + ['owners' => $this->ownersFrom($request)], $key);

        return response()->json(['data' => AssetPresenter::make($asset, true), 'replayed' => ! $created], $created ? 201 : 200, $created ? [] : ['Idempotency-Replayed' => 'true']);
    }

    public function register(Request $request): JsonResponse
    {
        $h = $this->household('assets.manage');
        $data = $request->validate(AssetRules::registration());
        $asset = $this->assets->registerFromTransaction($h, $this->userId(), $data['transaction_id'], $data + ['owners' => $this->ownersFrom($request)]);

        return response()->json(['data' => AssetPresenter::make($asset, true)], 201);
    }

    public function dispose(Request $request, string $asset, DisposalService $disposals): JsonResponse
    {
        $model = $this->asset('assets.dispose', $asset);
        $data = $request->validate(AssetRules::disposal());
        $disposal = $disposals->dispose($model->household_id, $this->userId(), $model->id, $data);

        return response()->json(['data' => [
            'asset_id' => $model->id, 'status' => Asset::query()->whereKey($model->id)->value('status'), 'disposed_on' => $disposal->disposed_on->format('Y-m-d'),
            'type' => $disposal->disposal_type, 'proceeds' => $disposal->proceeds, 'selling_costs' => $disposal->selling_costs,
            'book_value_at_disposal' => $disposal->book_value_at_disposal, 'gain_loss' => $disposal->gain_loss, 'journal_entry_id' => $disposal->journal_entry_id,
        ]], 201);
    }

    public function valuation(Request $request, string $asset, ValuationService $valuations): JsonResponse
    {
        $model = $this->asset('assets.valuate', $asset);
        $data = $request->validate(AssetRules::valuation());
        $v = $valuations->add($model->household_id, $this->userId(), $model->id, $data);

        return response()->json(['data' => ['id' => $v->id, 'asset_id' => $model->id, 'valued_on' => $v->valued_on->format('Y-m-d'), 'type' => $v->type, 'amount' => $v->amount]], 201);
    }

    public function schedule(string $asset): JsonResponse
    {
        $model = $this->asset('assets.view', $asset);

        return response()->json(['data' => DepreciationSchedule::query()->where('asset_id', $model->id)->orderBy('period_no')->get()->map(fn (DepreciationSchedule $s) => AssetPresenter::scheduleRow($s))->all()]);
    }

    public function priceAdvice(Request $request, string $asset, PriceAdvisorService $advisor): JsonResponse
    {
        $model = $this->asset('assets.view', $asset);
        $params = $request->validate(AssetRules::advisor());
        $result = $advisor->advise($model, $params);

        return response()->json(['data' => $result['advice']->toArray() + ['as_of' => $result['as_of'], 'price' => $result['price'], 'gain_loss_at_price' => $result['gain_loss_at_price']]]);
    }
}
