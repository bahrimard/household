<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Contracts;

use App\Modules\Accounting\Data\AccountView;

interface AccountDirectory
{
    public function find(string $householdId, string $accountId): ?AccountView;

    public function findByCode(string $householdId, string $code): ?AccountView;

    /**
     * Pastikan akun ada (idempoten); dibuat bila belum ada, di bawah akun induk $parentCode bila diberikan.
     *
     * @param  'asset'|'liability'|'equity'|'income'|'expense'  $type
     */
    public function ensureAccount(
        string $householdId,
        string $code,
        string $name,
        string $type,
        ?string $parentCode = null,
        bool $isContra = false,
        bool $isCash = false,
    ): AccountView;

    /** @return list<AccountView> akun aktif yang dapat diposting, opsional per tipe */
    public function postableAccounts(string $householdId, ?string $type = null): array;
}
