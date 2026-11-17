<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers\Api;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\TransactionFinder;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Domain\TransactionType;
use App\Modules\Accounting\Http\Controllers\FinanceController;
use App\Modules\Accounting\Http\Requests\TransactionRules;
use App\Modules\Accounting\Http\TransactionPresenter;
use App\Modules\Accounting\Models\Transaction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** REST: /api/v1/finance/transactions. Menghormati X-Household-Id dan Idempotency-Key. */
final class TransactionController extends FinanceController
{
    public function index(Request $request, TransactionFinder $finder): JsonResponse
    {
        $h = $this->household('finance.view');
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'in:'.implode(',', TransactionType::values())], 'status' => ['nullable', 'in:draft,pending,posted,voided'],
            'account_id' => ['nullable', 'uuid'], 'category_id' => ['nullable', 'uuid'], 'person_id' => ['nullable', 'uuid'],
            'counterparty_id' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:100'], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);
        $page = $finder->paginate($h, $filters, (int) ($filters['per_page'] ?? 25));

        return response()->json([
            'data' => collect($page->items())->map(fn ($r) => [
                'id' => $r->id, 'type' => $r->type, 'status' => $r->status, 'occurred_on' => $r->occurred_on, 'description' => $r->description,
                'amount' => bcadd((string) $r->amount, '0', 4), 'currency' => trim((string) $r->currency), 'person_id' => $r->person_id, 'reference_no' => $r->reference_no,
            ])->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    public function show(string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.view');

        return response()->json(['data' => TransactionPresenter::make($this->find($service, $h, $transaction), true)]);
    }

    public function store(Request $request, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.record');
        $data = $request->validate(TransactionRules::rules());
        $post = $request->boolean('post');
        if ($post) {
            $this->authorizeFor('finance.post', ResourceContext::household($h));
        }
        $key = $request->header('Idempotency-Key') ?: ($data['idempotency_key'] ?? null);

        [$transaction, $created] = $service->record($h, $this->userId(), $data, $key, $post, $this->allows('finance.approve'));

        return response()->json(['data' => TransactionPresenter::make($transaction, true), 'replayed' => ! $created], $created ? 201 : 200, $created ? [] : ['Idempotency-Replayed' => 'true']);
    }

    public function update(Request $request, string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.record');
        $data = $request->validate(TransactionRules::rules());

        return response()->json(['data' => TransactionPresenter::make($service->update($h, $this->uuid($transaction), $this->userId(), $data), true)]);
    }

    public function destroy(string $transaction, TransactionService $service): JsonResponse
    {
        $service->delete($this->household('finance.record'), $this->uuid($transaction), $this->userId());

        return response()->json(null, 204);
    }

    public function submit(string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.record');

        return response()->json(['data' => TransactionPresenter::make($service->submit($h, $this->uuid($transaction), $this->userId()))]);
    }

    public function approve(string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.approve');

        return response()->json(['data' => TransactionPresenter::make($service->approve($h, $this->uuid($transaction), $this->userId()))]);
    }

    public function post(string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.post');
        $posted = $service->post($h, $this->uuid($transaction), $this->userId(), $this->allows('finance.approve'));

        return response()->json(['data' => TransactionPresenter::make($this->find($service, $h, $transaction), true), 'journal_entry_id' => $posted->journalEntryId]);
    }

    public function void(Request $request, string $transaction, TransactionService $service): JsonResponse
    {
        $h = $this->household('finance.post');
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $reversalId = $service->void($h, $this->uuid($transaction), $this->userId(), $data['reason']);

        return response()->json(['data' => TransactionPresenter::make($this->find($service, $h, $transaction), true), 'reversal_journal_entry_id' => $reversalId]);
    }

    private function find(TransactionService $service, string $householdId, string $id): Transaction
    {
        return $service->findOrFail($householdId, $id);
    }

    /** Pastikan transaksi ada di rumah tangga aktif (selain itu 404, tanpa membocorkan keberadaannya). */
    private function uuid(string $id): string
    {
        $exists = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1
            && Transaction::query()->where('household_id', $this->current->requireId())->whereKey($id)->exists();

        return $exists ? $id : abort(404);
    }
}
