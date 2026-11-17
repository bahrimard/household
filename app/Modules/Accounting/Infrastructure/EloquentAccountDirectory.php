<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Infrastructure;

use App\Modules\Accounting\Application\AccountService;
use App\Modules\Accounting\Contracts\AccountDirectory;
use App\Modules\Accounting\Data\AccountView;
use App\Modules\Accounting\Models\Account;

final class EloquentAccountDirectory implements AccountDirectory
{
    public function __construct(private readonly AccountService $accounts) {}

    public function find(string $householdId, string $accountId): ?AccountView
    {
        $account = $this->accounts->find($householdId, $accountId);

        return $account === null ? null : self::view($account);
    }

    public function findByCode(string $householdId, string $code): ?AccountView
    {
        $account = Account::query()->where('household_id', $householdId)->where('code', $code)->first();

        return $account === null ? null : self::view($account);
    }

    public function ensureAccount(
        string $householdId,
        string $code,
        string $name,
        string $type,
        ?string $parentCode = null,
        bool $isContra = false,
        bool $isCash = false,
    ): AccountView {
        return self::view($this->accounts->ensure($householdId, $code, $name, $type, $parentCode, $isContra, $isCash));
    }

    public function postableAccounts(string $householdId, ?string $type = null): array
    {
        return Account::query()->where('household_id', $householdId)->where('is_postable', true)->where('is_active', true)
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->orderBy('code')->get()
            ->map(fn (Account $a) => self::view($a))->values()->all();
    }

    public static function view(Account $a): AccountView
    {
        return new AccountView($a->id, $a->household_id, $a->code, $a->name, $a->type, $a->is_contra, $a->is_cash, $a->parent_id, $a->is_postable);
    }
}
