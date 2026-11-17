<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Controllers;

use App\Modules\Access\Data\ResourceContext;
use App\Modules\Accounting\Application\AttachmentService;
use App\Modules\Accounting\Application\TransactionFinder;
use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Domain\TransactionType;
use App\Modules\Accounting\Http\Requests\TransactionRules;
use App\Modules\Accounting\Http\TransactionPresenter;
use App\Modules\Accounting\Models\Counterparty;
use App\Modules\Accounting\Models\TransactionAttachment;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Audit\Contracts\AuditReader;
use App\Modules\Family\Contracts\PersonDirectory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Daftar, formulir (sederhana/lanjutan), detail, dan siklus transaksi. Controller tipis: logika di TransactionService. */
final class TransactionController extends FinanceController
{
    public function index(Request $request, TransactionFinder $finder, AccountDirectory $accounts, PersonDirectory $people): View
    {
        $h = $this->household('finance.view');
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'],
            'type' => ['nullable', 'in:'.implode(',', TransactionType::values())], 'status' => ['nullable', 'in:draft,pending,posted,voided'],
            'account_id' => ['nullable', 'uuid'], 'category_id' => ['nullable', 'uuid'], 'person_id' => ['nullable', 'uuid'],
            'counterparty_id' => ['nullable', 'uuid'], 'q' => ['nullable', 'string', 'max:100'],
        ]);

        return view('accounting::transactions.index', [
            'transactions' => $finder->paginate($h, $filters),
            'filters' => $filters,
            'accounts' => $accounts->postableAccounts($h),
            'members' => $people->membersOf($h),
            'types' => TransactionType::cases(),
            'canRecord' => $this->allows('finance.record'),
        ]);
    }

    public function create(Request $request): View
    {
        $h = $this->household('finance.record');

        return view('accounting::transactions.form', $this->formData($h) + [
            'transaction' => null, 'lines' => [],
            'mode' => $request->query('mode') === 'advanced' ? 'advanced' : 'simple',
            'prefillType' => in_array($request->query('type'), TransactionType::values(), true) ? $request->query('type') : 'expense',
        ]);
    }

    public function store(Request $request, TransactionService $service): RedirectResponse|JsonResponse
    {
        $h = $this->household('finance.record');
        $data = $request->validate(TransactionRules::rules());
        $post = $request->boolean('post');
        if ($post) {
            $this->authorizeFor('finance.post', ResourceContext::household($h));
        }
        $key = $request->header('Idempotency-Key') ?: ($data['idempotency_key'] ?? null);

        [$transaction, $created] = $service->record($h, $this->userId(), $data, $key, $post, $this->allows('finance.approve'));

        if ($request->expectsJson()) {
            return response()->json(['data' => TransactionPresenter::make($transaction), 'replayed' => ! $created], $created ? 201 : 200, $created ? [] : ['Idempotency-Replayed' => 'true']);
        }

        return redirect()->route('finance.transactions.show', $transaction->id)
            ->with('status', $created ? ($transaction->status === 'posted' ? 'Transaksi dicatat dan diposting.' : 'Draf transaksi disimpan.') : 'Transaksi ini sudah pernah dikirim; tidak dibuat ganda.');
    }

    public function show(string $transaction, TransactionService $service, AccountDirectory $accounts, PersonDirectory $people): View
    {
        $h = $this->household('finance.view');
        $t = $service->findOrFail($h, $transaction);

        $accountNames = DB::table('accounts')->where('household_id', $h)->get(['id', 'code', 'name'])
            ->mapWithKeys(fn ($a) => [(string) $a->id => $a->code.' '.$a->name])->all();
        $journal = DB::table('journal_entries as e')->where('e.transaction_id', $t->id)->orderBy('e.created_at')->get()
            ->map(fn ($e) => [
                'id' => $e->id, 'date' => $e->entry_date, 'description' => $e->description, 'is_reversal' => $e->reversal_of_id !== null,
                'lines' => DB::table('journal_lines')->where('journal_entry_id', $e->id)->orderBy('line_no')->get()->all(),
            ])->all();

        return view('accounting::transactions.show', [
            't' => $t, 'journal' => $journal, 'accountNames' => $accountNames,
            'draftLines' => $t->lines()->get(),
            'attachments' => TransactionAttachment::query()->where('household_id', $h)->where('transaction_id', $t->id)->orderBy('created_at')->get(),
            'history' => $this->history($t->id),
            'counterparty' => $t->counterparty_id !== null ? Counterparty::query()->find($t->counterparty_id) : null,
            'personName' => $t->person_id !== null ? ($people->findPerson($t->person_id)?->fullName) : null,
            'can' => [
                'record' => $this->allows('finance.record'), 'post' => $this->allows('finance.post'), 'approve' => $this->allows('finance.approve'),
            ],
        ]);
    }

    public function edit(string $transaction, TransactionService $service): View|RedirectResponse
    {
        $h = $this->household('finance.record');
        $t = $service->findOrFail($h, $transaction);
        if ($t->status !== 'draft') {
            return redirect()->route('finance.transactions.show', $t->id)->withErrors(['domain' => 'Hanya draf yang dapat diubah.']);
        }

        return view('accounting::transactions.form', $this->formData($h) + [
            'transaction' => $t, 'lines' => $t->lines()->get()->toArray(), 'mode' => $t->is_advanced ? 'advanced' : 'simple', 'prefillType' => $t->type,
        ]);
    }

    public function update(Request $request, string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $data = $request->validate(TransactionRules::rules());
        $t = $service->update($h, $transaction, $this->userId(), $data);

        return redirect()->route('finance.transactions.show', $t->id)->with('status', 'Draf diperbarui.');
    }

    public function destroy(string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $service->delete($h, $transaction, $this->userId());

        return redirect()->route('finance.transactions.index')->with('status', 'Draf dihapus.');
    }

    public function submit(string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $service->submit($h, $transaction, $this->userId());

        return back()->with('status', 'Transaksi diajukan untuk persetujuan.');
    }

    public function returnToDraft(string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.record');
        $service->returnToDraft($h, $transaction, $this->userId());

        return back()->with('status', 'Transaksi dikembalikan ke draf.');
    }

    public function approve(string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.approve');
        $service->approve($h, $transaction, $this->userId());

        return back()->with('status', 'Transaksi disetujui.');
    }

    public function post(string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $service->post($h, $transaction, $this->userId(), $this->allows('finance.approve'));

        return back()->with('status', 'Transaksi diposting ke buku besar.');
    }

    public function void(Request $request, string $transaction, TransactionService $service): RedirectResponse
    {
        $h = $this->household('finance.post');
        $data = $request->validate(['reason' => ['required', 'string', 'max:1000']]);
        $service->void($h, $transaction, $this->userId(), $data['reason']);

        return back()->with('status', 'Transaksi di-void lewat jurnal pembalik.');
    }

    public function storeAttachment(Request $request, string $transaction, TransactionService $service, AttachmentService $attachments): RedirectResponse
    {
        $h = $this->household('finance.record');
        $request->validate(['file' => ['required', 'file']]);
        $attachments->store($h, $service->findOrFail($h, $transaction), $request->file('file'), $this->userId());

        return back()->with('status', 'Lampiran ditambahkan.');
    }

    public function downloadAttachment(string $transaction, string $attachment, TransactionService $service, Auditor $auditor): StreamedResponse
    {
        $h = $this->household('finance.view');
        $t = $service->findOrFail($h, $transaction);
        $file = TransactionAttachment::query()->where('household_id', $h)->where('transaction_id', $t->id)
            ->whereKey(preg_match('/^[0-9a-f-]{36}$/i', $attachment) === 1 ? $attachment : '00000000-0000-0000-0000-000000000000')->first() ?? abort(404);

        $auditor->fileAccess('finance_attachment', $file->id, 'download', $h, $this->userId());

        return Storage::disk($file->disk)->download($file->path, $file->original_name, [
            'Content-Type' => $file->mime_type, 'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroyAttachment(string $transaction, string $attachment, TransactionService $service, AttachmentService $attachments): RedirectResponse
    {
        $h = $this->household('finance.record');
        $attachments->delete($h, $service->findOrFail($h, $transaction), $attachment, $this->userId());

        return back()->with('status', 'Lampiran dihapus.');
    }

    /** @return array<string, mixed> */
    private function formData(string $householdId): array
    {
        return [
            'accounts' => app(AccountDirectory::class)->postableAccounts($householdId),
            'members' => app(PersonDirectory::class)->membersOf($householdId),
            'counterparties' => Counterparty::query()->where('household_id', $householdId)->where('is_active', true)->orderBy('name')->get(),
            'types' => TransactionType::cases(),
            'paymentMethods' => TransactionService::PAYMENT_METHODS,
            'householdId' => $householdId,
            'canPost' => $this->allows('finance.post'),
            'idempotencyKey' => (string) Str::uuid(),
        ];
    }

    /**
     * Riwayat audit transaksi (read-only) lewat kontrak AuditReader.
     *
     * @return list<array{action: string, user_id: ?string, at: string}>
     */
    private function history(string $transactionId): array
    {
        return array_map(
            fn ($e) => ['action' => $e->action, 'user_id' => $e->userId, 'at' => $e->at],
            app(AuditReader::class)->forSubject('transaction', $transactionId, 100),
        );
    }
}
