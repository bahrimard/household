<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Http\Requests;

use App\Modules\Accounting\Application\TransactionService;
use App\Modules\Accounting\Domain\TransactionType;
use Illuminate\Validation\Rule;

/** Aturan validasi bentuk input transaksi (aturan akuntansi ditegakkan di domain/service). */
final class TransactionRules
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        $scalar = fn (string $attribute, mixed $value, \Closure $fail) => is_scalar($value) || $value === null ? null : $fail('Nilai tidak valid.');

        return [
            'type' => ['required', Rule::in(TransactionType::values())],
            'occurred_on' => ['required', 'date_format:Y-m-d'],
            'description' => ['required', 'string', 'max:500'],
            'amount' => ['nullable', $scalar],
            'from_account_id' => ['nullable', 'uuid'],
            'to_account_id' => ['nullable', 'uuid'],
            'category_account_id' => ['nullable', 'uuid'],
            'person_id' => ['nullable', 'uuid'],
            'counterparty_id' => ['nullable', 'uuid'],
            'payment_method' => ['nullable', Rule::in(TransactionService::PAYMENT_METHODS)],
            'reference_no' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'activity_id' => ['nullable', 'uuid'],
            'lines' => ['nullable', 'array', 'max:50'],
            'lines.*' => ['array'],
            'lines.*.account_id' => ['nullable', 'uuid'],
            'lines.*.debit' => ['nullable', $scalar],
            'lines.*.credit' => ['nullable', $scalar],
            'lines.*.memo' => ['nullable', 'string', 'max:255'],
            'lines.*.person_id' => ['nullable', 'uuid'],
            'post' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:100'],
        ];
    }
}
