<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\AccountRef;
use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Accounting\Models\Account;

/** Memuat akun sebagai AccountRef (nilai domain) dengan selalu membatasi ke rumah tangga yang ditentukan. */
final class AccountRefs
{
    /**
     * @param  list<string|null>  $ids
     * @return array<string, AccountRef> id → akun
     */
    public function load(string $householdId, array $ids, bool $lock = false): array
    {
        $ids = array_values(array_unique(array_filter($ids, fn ($id) => is_string($id) && $id !== '')));
        if ($ids === []) {
            return [];
        }
        // id yang bukan UUID valid tidak boleh sampai ke query (kolom bertipe uuid).
        $ids = array_values(array_filter($ids, fn (string $id) => preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $id) === 1));
        if ($ids === []) {
            return [];
        }

        $query = Account::query()->where('household_id', $householdId)->whereIn('id', $ids)->orderBy('id');
        if ($lock) {
            $query->lockForUpdate();
        }

        $refs = [];
        foreach ($query->get() as $account) {
            $refs[$account->id] = self::ref($account);
        }

        return $refs;
    }

    public static function ref(Account $a): AccountRef
    {
        return new AccountRef(
            $a->id, $a->household_id, $a->code, $a->name, AccountType::from($a->type),
            $a->is_contra, $a->is_cash, $a->is_postable, $a->is_active, trim($a->currency),
        );
    }
}
