<?php

declare(strict_types=1);

namespace App\Modules\Accounting\Application;

use App\Modules\Accounting\Domain\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountRevision;
use App\Modules\Audit\Contracts\Auditor;
use App\Modules\Family\Contracts\HouseholdDirectory;
use App\Shared\Domain\DomainRuleViolation;
use Illuminate\Support\Facades\DB;

/** Pengelolaan bagan akun: buat, ubah metadata, pindah induk, nonaktifkan, hapus (hanya akun kosong). Selalu per rumah tangga. */
final class AccountService
{
    public function __construct(
        private readonly Auditor $auditor,
        private readonly HouseholdDirectory $households,
    ) {}

    public function find(string $householdId, string $accountId): ?Account
    {
        if (! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $accountId)) {
            return null;
        }

        return Account::query()->where('household_id', $householdId)->whereKey($accountId)->first();
    }

    public function findOrFail(string $householdId, string $accountId): Account
    {
        return $this->find($householdId, $accountId) ?? abort(404);
    }

    /**
     * @param  array{code: string, name: string, type: string, parent_id?: ?string, is_postable?: bool, is_cash?: bool, is_contra?: bool, description?: ?string}  $data
     */
    public function create(string $householdId, string $userId, array $data): Account
    {
        $code = trim((string) $data['code']);
        if (! preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]{0,19}$/', $code)) {
            throw new DomainRuleViolation('Kode akun hanya boleh huruf, angka, titik, dan strip (maksimal 20 karakter).', 'code');
        }
        $type = AccountType::tryFrom((string) $data['type']) ?? throw new DomainRuleViolation('Tipe akun tidak valid.', 'type');
        $isCash = (bool) ($data['is_cash'] ?? false);
        $isPostable = (bool) ($data['is_postable'] ?? true);
        if ($isCash && ($type !== AccountType::Asset || ! $isPostable)) {
            throw new DomainRuleViolation('Hanya akun aset yang dapat diposting yang boleh ditandai sebagai kas/bank.', 'is_cash');
        }

        return DB::transaction(function () use ($householdId, $userId, $data, $code, $type, $isCash, $isPostable) {
            if (Account::query()->where('household_id', $householdId)->where('code', $code)->exists()) {
                throw new DomainRuleViolation("Kode akun {$code} sudah dipakai.", 'code');
            }
            $parent = $this->resolveParent($householdId, $data['parent_id'] ?? null, $type, null);

            $account = Account::query()->create([
                'household_id' => $householdId,
                'parent_id' => $parent?->id,
                'code' => $code,
                'name' => trim((string) $data['name']),
                'type' => $type->value,
                'is_contra' => (bool) ($data['is_contra'] ?? false),
                'is_cash' => $isCash,
                'is_postable' => $isPostable,
                'is_system' => false,
                'is_active' => true,
                'currency' => $this->currency($householdId),
                'description' => $data['description'] ?? null,
                'sort_order' => ((int) Account::query()->where('household_id', $householdId)->max('sort_order')) + 10,
            ]);
            $this->auditor->record('finance.account.created', $householdId, 'account', $account->id, ['code' => $code, 'type' => $type->value], $userId);

            return $account;
        });
    }

    /**
     * Ubah akun. Metadata aman (nama, deskripsi, urutan, induk) selalu boleh; kode, tipe, dan flag hanya
     * bila akun belum punya jurnal dan bukan akun bawaan sistem (jangan memanipulasi data yang sudah diposting).
     *
     * @param  array<string, mixed>  $data
     */
    public function update(string $householdId, string $accountId, string $userId, array $data): Account
    {
        return DB::transaction(function () use ($householdId, $accountId, $userId, $data) {
            $account = Account::query()->where('household_id', $householdId)->whereKey($accountId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Akun tidak ditemukan.');
            $before = $this->snapshot($account);
            $hasLines = $this->hasJournalLines($account->id);

            $structuralChange = false;
            foreach (['code', 'type'] as $field) {
                if (isset($data[$field]) && (string) $data[$field] !== (string) $account->{$field}) {
                    $structuralChange = true;
                }
            }
            foreach (['is_postable', 'is_cash', 'is_contra'] as $flag) {
                if (array_key_exists($flag, $data) && (bool) $data[$flag] !== (bool) $account->{$flag}) {
                    $structuralChange = true;
                }
            }
            if ($structuralChange && ($hasLines || $account->is_system)) {
                throw new DomainRuleViolation('Kode, tipe, dan sifat akun tidak dapat diubah karena akun sudah memiliki jurnal atau merupakan akun bawaan.', 'code');
            }

            if (isset($data['code']) && $data['code'] !== $account->code) {
                if (! preg_match('/^[0-9A-Za-z][0-9A-Za-z.\-]{0,19}$/', (string) $data['code'])) {
                    throw new DomainRuleViolation('Kode akun tidak valid.', 'code');
                }
                if (Account::query()->where('household_id', $householdId)->where('code', $data['code'])->whereKeyNot($account->id)->exists()) {
                    throw new DomainRuleViolation("Kode akun {$data['code']} sudah dipakai.", 'code');
                }
                $account->code = (string) $data['code'];
            }
            if (isset($data['type']) && $data['type'] !== $account->type) {
                if (AccountType::tryFrom((string) $data['type']) === null) {
                    throw new DomainRuleViolation('Tipe akun tidak valid.', 'type');
                }
                if (Account::query()->where('parent_id', $account->id)->exists()) {
                    throw new DomainRuleViolation('Tipe tidak dapat diubah karena akun memiliki sub-akun.', 'type');
                }
                $account->type = (string) $data['type'];
            }
            foreach (['is_postable', 'is_cash', 'is_contra'] as $flag) {
                if (array_key_exists($flag, $data)) {
                    $account->{$flag} = (bool) $data[$flag];
                }
            }
            if ($account->is_cash && ($account->type !== 'asset' || ! $account->is_postable)) {
                throw new DomainRuleViolation('Hanya akun aset yang dapat diposting yang boleh ditandai sebagai kas/bank.', 'is_cash');
            }
            if (isset($data['name'])) {
                $account->name = trim((string) $data['name']);
            }
            if (array_key_exists('description', $data)) {
                $account->description = $data['description'] !== null ? (string) $data['description'] : null;
            }
            if (isset($data['sort_order'])) {
                $account->sort_order = max(0, (int) $data['sort_order']);
            }
            if (array_key_exists('parent_id', $data)) {
                $parent = $this->resolveParent($householdId, $data['parent_id'], AccountType::from($account->type), $account->id);
                $account->parent_id = $parent?->id;
            }

            if ($account->isDirty()) {
                $this->saveRevision($account, $before, $userId);
                $this->auditor->record('finance.account.updated', $householdId, 'account', $account->id, ['fields' => array_keys($account->getDirty())], $userId);
            }

            return $account;
        });
    }

    /** Aktifkan/nonaktifkan. Menonaktifkan hanya bila saldo nol (akun tetap tampil di laporan historis). */
    public function setActive(string $householdId, string $accountId, string $userId, bool $active): Account
    {
        return DB::transaction(function () use ($householdId, $accountId, $userId, $active) {
            $account = Account::query()->where('household_id', $householdId)->whereKey($accountId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Akun tidak ditemukan.');
            if (! $active) {
                $net = DB::table('journal_lines')->where('account_id', $account->id)->selectRaw('COALESCE(SUM(debit),0) - COALESCE(SUM(credit),0) AS net')->value('net');
                if (bccomp((string) $net, '0', 4) !== 0) {
                    throw new DomainRuleViolation('Akun yang masih memiliki saldo tidak dapat dinonaktifkan.');
                }
            }
            $before = $this->snapshot($account);
            $account->is_active = $active;
            if ($account->isDirty()) {
                $this->saveRevision($account, $before, $userId);
                $this->auditor->record($active ? 'finance.account.activated' : 'finance.account.deactivated', $householdId, 'account', $account->id, [], $userId);
            }

            return $account;
        });
    }

    /** Hapus akun yang belum dipakai sama sekali. */
    public function delete(string $householdId, string $accountId, string $userId): void
    {
        DB::transaction(function () use ($householdId, $accountId, $userId) {
            $account = Account::query()->where('household_id', $householdId)->whereKey($accountId)->lockForUpdate()->first()
                ?? throw new DomainRuleViolation('Akun tidak ditemukan.');
            if ($account->is_system) {
                throw new DomainRuleViolation('Akun bawaan sistem tidak dapat dihapus.');
            }
            $used = $this->hasJournalLines($account->id)
                || Account::query()->where('parent_id', $account->id)->exists()
                || DB::table('transactions')->where(fn ($q) => $q->where('from_account_id', $account->id)->orWhere('to_account_id', $account->id)->orWhere('category_account_id', $account->id))->exists()
                || DB::table('transaction_lines')->where('account_id', $account->id)->exists()
                || DB::table('recurring_transactions')->where(fn ($q) => $q->where('from_account_id', $account->id)->orWhere('to_account_id', $account->id)->orWhere('category_account_id', $account->id))->exists();
            if ($used) {
                throw new DomainRuleViolation('Akun sudah dipakai (jurnal, transaksi, atau sub-akun); nonaktifkan saja.');
            }
            $account->delete();
            $this->auditor->record('finance.account.deleted', $householdId, 'account', $accountId, ['code' => $account->code], $userId);
        });
    }

    /**
     * Pastikan akun ada (idempoten), dipakai modul lain lewat AccountDirectory. Akun yang sudah ada dikembalikan apa adanya
     * (tidak dipindah/diubah); induk yang tidak ditemukan berarti akun dibuat di tingkat atas.
     */
    public function ensure(string $householdId, string $code, string $name, string $type, ?string $parentCode, bool $isContra, bool $isCash): Account
    {
        $accountType = AccountType::tryFrom($type) ?? throw new DomainRuleViolation('Tipe akun tidak valid.', 'type');

        return DB::transaction(function () use ($householdId, $code, $name, $accountType, $parentCode, $isContra, $isCash) {
            DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ['account:'.$householdId.':'.$code]);

            $existing = Account::query()->where('household_id', $householdId)->where('code', $code)->first();
            if ($existing !== null) {
                if ($existing->type !== $accountType->value) {
                    throw new DomainRuleViolation("Akun {$code} sudah ada dengan tipe berbeda ({$existing->type}).", 'type');
                }

                return $existing;
            }

            $parent = null;
            if ($parentCode !== null) {
                $parent = Account::query()->where('household_id', $householdId)->where('code', $parentCode)->first();
                if ($parent !== null && $parent->type !== $accountType->value) {
                    throw new DomainRuleViolation("Induk {$parentCode} bertipe {$parent->type}, tidak cocok dengan tipe {$accountType->value}.", 'parent');
                }
            }

            $account = Account::query()->create([
                'household_id' => $householdId,
                'parent_id' => $parent?->id,
                'code' => $code,
                'name' => $name,
                'type' => $accountType->value,
                'is_contra' => $isContra,
                'is_cash' => $isCash && $accountType === AccountType::Asset,
                'is_postable' => true,
                'is_system' => true,
                'is_active' => true,
                'currency' => $this->currency($householdId),
                'sort_order' => ((int) Account::query()->where('household_id', $householdId)->max('sort_order')) + 10,
            ]);
            $this->auditor->record('finance.account.created', $householdId, 'account', $account->id, ['code' => $code, 'type' => $accountType->value, 'source' => 'ensure']);

            return $account;
        });
    }

    public function hasJournalLines(string $accountId): bool
    {
        return DB::table('journal_lines')->where('account_id', $accountId)->exists();
    }

    /** @return list<Account> semua akun rumah tangga terurut kode */
    public function all(string $householdId): array
    {
        return Account::query()->where('household_id', $householdId)->orderBy('code')->get()->all();
    }

    private function resolveParent(string $householdId, mixed $parentId, AccountType $type, ?string $selfId): ?Account
    {
        if ($parentId === null || $parentId === '') {
            return null;
        }
        $parent = $this->find($householdId, (string) $parentId) ?? throw new DomainRuleViolation('Akun induk tidak ditemukan.', 'parent_id');
        if ($parent->type !== $type->value) {
            throw new DomainRuleViolation('Akun induk harus bertipe sama ('.$type->label().').', 'parent_id');
        }
        if ($selfId !== null) {
            $cursor = $parent;
            $guard = 0;
            while ($cursor !== null && $guard++ < 50) {
                if ($cursor->id === $selfId) {
                    throw new DomainRuleViolation('Akun induk tidak boleh berupa akun itu sendiri atau turunannya.', 'parent_id');
                }
                $cursor = $cursor->parent_id !== null ? Account::query()->find($cursor->parent_id) : null;
            }
        }

        return $parent;
    }

    private function currency(string $householdId): string
    {
        $household = $this->households->findHousehold($householdId) ?? throw new DomainRuleViolation('Rumah tangga tidak ditemukan.');

        return strtoupper($household->baseCurrency);
    }

    /** @return array<string, mixed> */
    private function snapshot(Account $a): array
    {
        return $a->only(['code', 'name', 'type', 'parent_id', 'is_contra', 'is_cash', 'is_postable', 'is_active', 'description', 'sort_order', 'version']);
    }

    /** @param  array<string, mixed>  $before */
    private function saveRevision(Account $account, array $before, string $userId): void
    {
        AccountRevision::query()->create([
            'account_id' => $account->id,
            'version' => $account->version,
            'snapshot' => $before,
            'changed_by_user_id' => $userId,
        ]);
        $account->version = $account->version + 1;
        $account->save();
    }
}
